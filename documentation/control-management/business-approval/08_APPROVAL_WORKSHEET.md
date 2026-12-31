# 08 — Business Decision & Approval Worksheet

**Hướng dẫn sử dụng:** Ghi nhận chính thức quyết định phê duyệt theo phiên làm việc đã xác thực. *(Chữ ký bản cứng / biên bản hội đồng có thể đính kèm bổ sung vào cột tham chiếu khi lưu trữ giấy.)*

**Ngày họp / Phê duyệt:** `17 / 12 / 2026`  
**Mã biên bản / Phiên phê duyệt:** `CM-APPROVAL-20261217`  
**Chủ trì phê duyệt:** `Authorized Session Approver (Project Owner)`

---

## Phần 1 — Bảng ghi nhận phê duyệt từng quyết định (`14 / 14 APPROVED`)

| Decision ID | Nội dung quyết định | Quyết định | Phương án chọn | Điều kiện đi kèm | Người phê duyệt | Chức danh | Ngày duyệt | Tham chiếu biên bản |
|---|---|---|---|---|---|---|---|---|
| `BLK-01` | Legacy `rce` orphan (`1.316` dòng) | `APPROVED` | Option A (Preserve nguyên trạng) | Lọc live bằng `INNER JOIN risks`; vá 5 hàm đọc `DISC-08` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-02` | Target CE Semantics (`current ∪ planned` + Shadow) | `APPROVED` | Option A + C (Preserve + Shadow 598 Risks) | Bảo toàn `phase4_unified` & 3 DB triggers | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-03A` | Critical Measure Gate & ngưỡng trần | `APPROVED` | Option 4 (Hard Gate + Exception) | Cap `0.10` (`NOT_IMPLEMENTED`/`FAILED`), `0.30` (`NOT_ASSESSED`) trong `cm_gate_policy_rules` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-03B` | Chính sách `APPROVED_EXCEPTION` | `APPROVED` | Option A (Time-bound + Auto-revert) | TTL `90d` (High/Critical) / `180d` (Medium/Low); Cap `0.30`; SoD | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-03C` | Mô hình Risk-Level `Coverage` | `APPROVED` | Option A (`Final_OCE × Coverage`) | `Coverage ∈ (0,1]`; bắt buộc giải trình khi `< 1.0` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-03D` | Quản trị `Weight_L` & `Weight_I` | `APPROVED` | Option A (2 trục `SUM(w)` versioned) | Maker–Checker; không sửa kỳ cũ | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-04A` | Legacy `risk_controls` orphan (`200` dòng) | `APPROVED` | Option A (Preserve) | Vá 2 deletion guards (`INNER JOIN risks`) | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-04B` | `ce_control_library_translations` orphan (`37` cặp) | `APPROVED` | Option A (Preserve, hoãn FK) | Giữ nguyên `148` dòng (`74` active + `74` orphan) | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `BLK-04C` | `project_risks` dangling (`2739`, `2997`) | `APPROVED` | Option A (Preserve trong CM) | Không tự sửa Project `937`; đọc qua `INNER JOIN risks` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `CC-01` | Bridge `cm_control_implementations → framework_controls` | `APPROVED` | Option A (1:1 `framework_control_id`) | Không chuyển đổi `1,801` implicit rows | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `CC-02` | Grandfathering `12` dòng live `rce` (`draft`) | `APPROVED` | Option A (Read-only grandfathering) | Không auto-approve `draft` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `CC-03` | Ownership & Versioning Control/Measure Catalog | `APPROVED` | Option A (Maker–Checker + Versioning) | `approved_by <> created_by` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `CC-04` | Implementation Scope Taxonomy & Option C Team | `APPROVED` | Option A (5 `scope_type` + Option C) | Cascade chỉ `INHERITED`, bảo toàn `OVERRIDDEN` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |
| `CC-05` | RBAC `cm.*`, Maker–Checker SoD & Immutable Audit | `APPROVED` | Option A (`10` quyền `cm.*` + triggers) | `0` dùng `permission_to_user`; `AUDITOR` 3 quyền đọc; Retention: Online `2 năm` + Archive `>= 5 năm` | Authorized Session Approver | Project / Business Owner | `2026-12-17` | `CM-APPROVAL-20261217` |

---

## Phần 2 — Thông số chính thức cho `BLK-03` & `CC-05` (Đã phê duyệt `2026-12-17`)

- **Critical Gate Cap — `NOT_IMPLEMENTED` (L / I):** `0.1000 / 0.1000`
- **Critical Gate Cap — `FAILED` (L / I):** `0.1000 / 0.1000`
- **Critical Gate Cap — `NOT_ASSESSED` (L / I):** `0.3000 / 0.3000`
- **Approved Exception — Thời hạn tối đa / Trần OCE / Người duyệt:** `90 ngày (High/Critical) / 180 ngày (Medium/Low)` / `Cap 0.3000` / `RISK_MANAGER | CENTER_DIRECTOR | CISO (SoD != requester)` + Auto-revert khi hết hạn
- **Coverage — Công thức / Ngưỡng yêu cầu bằng chứng:** `Applied_OCE = Final_OCE × Coverage (Option A, Coverage ∈ (0,1])`; bắt buộc giải trình khi `Coverage < 1.0`
- **Weights — Quy tắc chuẩn hóa & Chu kỳ hiệu lực:** `Weight_L / Weight_I >= 0`, tự chuẩn hóa theo `SUM(w)`, versioned + `effective_from` + Maker–Checker
- **Audit Retention (`CC-05`):** `Online 2 năm` trên `cm_audit_log` + `Archive lạnh >= 5 năm`

---

## Phần 3 — Gate E: Phê duyệt độc lập chuyển sang Implementation

- **Gate A–D Verified By:** `Automated & Live Verification (Reports 18, 23–26)` (`Date: 17/12/2026`)
- **Gate E Decision:** `[X] AUTHORIZED (Dev/Test Only — mbrisk_test123)   [ ] DEFERRED   [ ] REJECTED`
- **Approver Name & Title:** `Authorized Session Approver (Project Owner)`
- **Signature / Reference:** `CM-GATE-E-20261217` *(Wet-ink countersignature if required for paper archive: `________________________`)*
