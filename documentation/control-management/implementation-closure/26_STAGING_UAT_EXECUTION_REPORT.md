# 26 — STAGING / UAT EXECUTION REPORT (`mbrisk_uat`)

**Timestamp:** `2026-12-17 17:51–17:53 (+07:00)`  
**Môi trường triển khai:** **`mbrisk_uat`** (Staging/UAT — **0** thay đổi trên `mbriskdata` hay Production)  
**Trạng thái Staging/UAT:** **`STAGING_UAT_DEPLOYED_AND_VERIFIED`** *(Production Go-Live vẫn **`NOT AUTHORIZED`** — yêu cầu phê duyệt Go-Live độc lập sau khi Business/Risk/Audit hoàn tất UAT Sign-off)*.

---

## 1. Kết quả triển khai & kiểm chứng trên `mbrisk_uat`

| Hạng mục | Kết quả | Bằng chứng cụ thể |
| :--- | :---: | :--- |
| **1. Pre-UAT Backup (`mbrisk_uat`)** | **`PASS`** | `/Users/code_prj/mbrisk/backups/cm_uat_pre_migration_20261217.sql` (`SHA-256: 6c3fbb9d8e2b315747f5457d898e0c5341204f80a007ecd4975c668bf0ec3ffd`) |
| **2. Migration `143` trên `mbrisk_uat` (chạy 2 lần idempotent)** | **`PASS`** | `12` bảng `cm_*`, `2` triggers bất biến (`trg_cm_audit_log_no_update`, `trg_cm_audit_log_no_delete`), `4` `cm_gate_policy_rules`, `10` quyền `cm.*` |
| **3. Ma trận Unified RBAC đủ `11` UAT Roles** | **`PASS`** | `GLOBAL_ADMIN=10`, `RISK_MANAGER=8`, `AUDITOR=3` (chỉ đọc), `TEAM_LEAD=5`, `CENTER_DIRECTOR=5`, `ASSET_OWNER=4`, `RISK_OWNER=4`, `risk_approver_l2=4`, `RISK_TEAM=3`, `USER=2`, `risk_reviewer_l1=2` (`0` dùng `permission_to_user`) |
| **4. 598-Risk Shadow Calculation trên `mbrisk_uat`** | **`PASS`** | `598/598` live Risks evaluated; `1,316` orphan `rce` excluded; `12` grandfathered rows on `7` Risks (`1046, 1059, 1061, 1062, 1064, 1555, 2998`) preserved; `phase4_unified = 598/598`; `uses_de = false = 598/598`; **`unexpected_delta_count = 0`** |
| **5. Bảo toàn dữ liệu Legacy/Orphan trên `mbrisk_uat`** | **`PASS`** | `ce_control_library = 37`, `rce = 1,328`, `risk_controls = 200`, `project_risks = 2` nguyên vẹn |
| **6. Fail-Closed HTTP/API Smoke Test (`mbrisk_uat`)** | **`PASS (7/7)`** | Phát hiện & cấp `GRANT ALL PRIVILEGES ON mbrisk_uat.*` cho `mbriskuser` (chỉ trên `mbrisk_uat`); xác nhận `HTTP 302` trên cả 5 màn hình `/control-management/*.php`, `HTTP 401` (`Authentication required`) trên `GET /api/index.php`, `HTTP 403` (`Invalid CSRF token`) trên `POST /api/index.php` |
| **7. Bảo toàn `mbriskdata` (Zero-Mutation Proof)** | **`PASS (7/7)`** | `CHECKSUM TABLE` 7 bảng lõi của `mbriskdata` khớp 100% trước/sau (`risks=2162853207`, `risk_scoring=2221838576`, `ce_control_library=508880854`, `rce=3025495223`, `risk_controls=350101328`, `project_risks=4023494292`, `roles=3937363722`) |

---

## 2. Safety Attestation & Điều kiện trước Production Go-Live

- **Writes to `mbriskdata`:** **`0`** | **CE Pipeline edits:** **`0`** | **Orphan deleted:** **`0`** | **Production changes:** **`0`**.
- **Điều kiện bắt buộc trước khi triển khai Production (`mbriskdata`):**
  1. Risk Manager + Center Director + Internal Audit thực hiện UAT trên `mbrisk_uat` và ký biên bản **UAT Sign-Off**.
  2. Chữ ký độc lập **Production Go-Live Approval** (tách biệt hoàn toàn với Gate E Dev/Test và Staging/UAT).


---

## 3. KẾT QUẢ BROWSER UAT & UI/API MỞ RỘNG (`2026-12-18 13:13 +07:00`)

- **Thành phần mở rộng đã kiểm chứng:** `CmEvidenceService.php`, `/control-management/api/evidence.php`, form nhập/duyệt Measure Assessment (`assessments.php`), form tạo Risk–Control Mapping & Shadow Sync (`risk_mappings.php`), và menu Sidebar RBAC (`sidebar.php`).
- **Automated Tests (`mbrisk_test123`):** `tests/cm_control_management_test.php` **`24 / 24 PASS`** (bao gồm `CM-EV-01..03`).
- **Live Browser UAT trên container cô lập `mbrisk-uat-web` (`http://127.0.0.1:18080` → `mbrisk_uat`, đã gỡ container sau khi test):**
  - Host-verified origin: `http://127.0.0.1:18080` (`blocked_origins: none`).
  - `/control-management/index.php`, `assessments.php`, `risk_mappings.php`: redirect sạch về trang đăng nhập `MBIT - Risk Management` kèm cảnh báo `Authentication required.`, **`0` lỗi PHP / `0` lỗi JS console**.
  - `/control-management/api/index.php?resource=catalog` & `/control-management/api/evidence.php?id=1`: trả chính xác `HTTP 401` JSON `{"ok":false,"error":"Authentication required"}`.
  - Bằng chứng ảnh chụp cuối phiên: `/Users/pope/.gemini/antigravity/brain/2305a8ca-2194-41e4-bf31-2bc7203006ec/browser_evidence/38907c2d-1256-4aea-bec2-18f128562850/final_step_9.png`.
- **Bảo toàn `mbriskdata`:** `CHECKSUM TABLE` 7/7 bảng lõi khớp 100% (`0` ghi vào `mbriskdata`).
