# Duplicate Risk (Create from Existing Risk)

Tạo một Risk **mới, hoàn toàn độc lập** dựa trên một Risk có sẵn dùng làm template. Đây **không phải** thao tác clone bản ghi database: mọi định danh (Risk ID, Risk Code, Reference ID, External ID) và mọi lịch sử workflow (approval, review, audit, incident) đều được tạo mới theo đúng luồng "Add New Risk" chuẩn.

> **Liên quan:** [RISK_APPROVAL_AND_LIFECYCLE.md](./RISK_APPROVAL_AND_LIFECYCLE.md) (workflow trạng thái), [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md) (điểm inherent/current/target), [SSOT_PHASE1_RELEASE_GATE.md](./SSOT_PHASE1_RELEASE_GATE.md) (scores)

---

## 1. Overview

| Đặc điểm | Hành vi |
|----------|---------|
| Truy cập | Trang chi tiết Risk → **Actions → Duplicate Risk** |
| Entry | `management/duplicate_risk.php` (`?code=` hoặc `?id=`) |
| Core service | `includes/risk_duplicate.php` |
| Risk Code | Tự sinh **bởi luồng tạo Risk chuẩn** (`submit_risk()` → `generate_risk_code()`), dựa trên **Team được chọn cho Risk mới** |
| Workflow | Risk mới vào trạng thái ban đầu chuẩn (`status=new`, chờ phê duyệt) — **không** kế thừa trạng thái nguồn |
| Nguồn | Chỉ **đọc** (không sửa dữ liệu nguồn; chỉ thêm 1 dòng audit) |

---

## 2. Luồng xử lý

```
Actions → Duplicate Risk
      ↓
Duplicate Risk UI  (management/duplicate_risk.php)
      ↓  điền sẵn dữ liệu business từ Risk nguồn (risk_duplicate_load_source)
      ↓
User review/sửa (có thể đổi Team, Owner, Regulation, Assessment...)
      ↓
Submit (POST, CSRF + RBAC)
      ↓
risk_duplicate_create()  ── transaction ──
      ├─ submit_risk()          → tạo risk + sinh Risk Code + junctions
      ├─ submit_risk_scoring()  → điểm inherent (copy từ nguồn)
      ├─ copy current/target assessment (nếu chọn Copy)
      ├─ copy risk→control relationships (nếu chọn copy controls)
      ├─ recompute scores (CE/LI engine hiện có)
      ├─ risk_version_submit_finalize_create()
      ├─ assets / tags
      ├─ duplicated_from_risk_id + duplicated_at
      └─ audit log
      ↓
Commit → redirect về trang Risk mới + thông báo thành công
```

---

## 3. Risk Code — không bao giờ copy từ nguồn

Risk Code mới được sinh **duy nhất bởi cơ chế chuẩn**, không có generator riêng cho Duplicate:

```
submit_risk()                                  includes/functions.php:7171
  ↓  SELECT center_id FROM team WHERE value = :team_id      (line 7234)
  ↓  INSERT risks (…, team_id, center_id, …)
  ↓
generate_risk_code($last_insert_id)            includes/functions.php:30498
  ↓  SELECT team_id FROM risks WHERE id = :risk_id
  ↓  SELECT center_id FROM team WHERE value = :team_id
  ↓  SELECT prefix FROM centers WHERE id = :center_id
  →  center.prefix . '-' . risk_id
```

Chuỗi phân giải: **Team được chọn trên Risk mới → team.center_id → centers.prefix → risk_code.**

- Prefix lấy từ **Center của Team được chọn cho Risk mới** (không lấy prefix từ Risk nguồn).
- Nếu giữ nguyên Team → prefix giữ nguyên (vd `KDL-1663` khi nguồn `KDL-1045`).
- Nếu đổi Team sang Center khác → prefix đổi theo Center mới (vd nguồn `KDL-1045` → mới `TTQTCNTT-1664`).
- Sequence number = `risks.id` (auto-increment) → **an toàn đồng thời** (không dùng `MAX(id)+1`).

`generate_risk_code()` chỉ có 2 caller trong codebase: `submit_risk()` (functions.php:7407) và Excel import backfill (ImportService.php:3350). `risk_duplicate.php` **không** chứa cơ chế sinh mã riêng; chỉ gọi `get_risk_code()` để đọc lại mã đã lưu.

---

## 4. Định danh mới (không copy)

| Trường | Hành vi |
|--------|---------|
| `risk.id` | Auto-increment mới (khác nguồn) |
| `risk.risk_code` | Sinh bởi `submit_risk()` → `generate_risk_code()` (xem mục 3) |
| `risk.reference_id` | Sinh mới duy nhất (`DUP…`) nếu để trống — không bao giờ copy từ nguồn |
| `risk.external_id` | `NULL` (không copy từ nguồn; giống luồng Add Risk thủ công) |
| `risk.duplicated_from_risk_id` | Ghi lại id nguồn (truy vết) |
| `risk.duplicated_at` | Thời điểm duplicate |

> `external_id`/`reference_id` là khóa nhận diện của Excel Import. Vì Risk duplicate có `external_id=NULL` và `reference_id` mới duy nhất, các lần import sau sẽ **không** khớp nhầm Risk duplicate với Risk nguồn.

---

## 5. Dữ liệu business được copy (có thể sửa)

- **Subject** (bắt buộc) — copy, sửa được
- **Description / Risk Assessment** (bắt buộc) — copy, sửa được
- **Asset** — copy (widget assets), đổi được
- **Team** — copy, đổi được (quan trọng khi muốn tạo risk tương tự cho team khác)
- **Owner** — copy, đổi được
- **Regulation / Framework** — copy, đổi được (lấy từ bảng `frameworks`, không hard-code ISO/SWIFT/PCI/Cloud)
- **Risk Source, Category, Location, CIA impact, Notes, Tags, Additional Stakeholders, Related Teams, Risk/Threat catalog mapping** — copy, sửa được

Các trường scoring inherent (Classic/CVSS/DREAD/OWASP/Custom/Contributing) copy qua `submit_risk_scoring()`.

---

## 6. Assessment — Copy / Reset

- **Inherent Assessment**: luôn **Copy from source**.
- **Current Assessment**: `Copy` / `Reset` (mặc định **Reset**).
- **Target Assessment**: `Copy` / `Reset` (mặc định **Reset**).

Hành vi:
- **Copy**: copy `current_likelihood/current_impact` & `target_likelihood/target_impact` + copy control relationships, rồi recompute bằng engine hiện có:
  - `risk_calculation_refresh_after_li_update()` (risk `LI_BASED`)
  - `persist_risk_scores_from_ce()` (risk `CE_BASED`)
- **Reset**: không gán current/target → Risk mới ở trạng thái chuẩn như "Add New Risk" (không bịa default điểm; không ép current/target bằng inherent).

`risk_mode` / `calculation_method` được giữ từ nguồn để đảm bảo scoring CE/LI nhất quán nội bộ. Quy tắc `target ≤ current` được kiểm tra (cùng quy tắc `risk_target_validate_li_change()`).

---

## 7. Controls

- **Do not copy controls**
- **Copy current controls**
- **Copy current + target controls** (mặc định)

Chỉ tạo **bản ghi quan hệ mới** (`risk_control_effectiveness`, `risk_controls`, `ce_risk_controls`) với PK auto-increment mới và `risk_id` mới; **không** nhân bản bản ghi master `framework_controls`. Không tự sinh synthetic controls nếu nguồn không có.

---

## 8. Dữ liệu KHÔNG được copy

Approval history · Review history · Audit history · Workflow history · Comments · Notifications · Incidents · Previous review results · Approval status · Review status · Audit log.

Risk nguồn `APPROVED` → Risk mới **không** tự động APPROVED; vào trạng thái ban đầu chuẩn (`status=new`, `approval_status=PENDING_APPROVAL` theo luồng phê duyệt hiện có).

---

## 9. RBAC / Authorization

Bảo vệ 2 lớp (menu ẩn **không** phải ranh giới bảo mật):

1. **Trang** (`duplicate_risk.php`):
   - `rbac_require_risk_view($source_id)` — phải đọc được Risk nguồn (chống IDOR)
   - `rbac_authorize($uid, 'submit_risks')` — đúng quyền tạo Risk mới
2. **Service** (`risk_duplicate_create()`): kiểm tra lại `rbac_can($uid, 'submit_risks')` và `rbac_require_risk_view($source_id)`.

CSRF: `validate_csrf_token()` trên POST. `source_risk_id` từ browser được re-validate và đối chiếu với id đã resolve ở URL.

---

## 10. Transaction & an toàn

- Toàn bộ tạo mới nằm trong `$db->beginTransaction()` → `commit()`.
- Nếu lỗi: `rollBack()`; **compensation** bằng `delete_risk()` khi một service lồng nhau (CE/version) tự commit trên connection dùng chung.
- Retry transient deadlock (SQLSTATE 40001 / 1213) tối đa 3 lần — hai user duplicate đồng thời vẫn nhận mã duy nhất.
- Không để lại Risk cụt / quan hệ mồ côi / dữ liệu scoring thiếu nhất quán.

---

## 11. Thay đổi database (migration)

`migrations/20260790_duplicate_risk.sql` — idempotent:

```sql
ALTER TABLE risks
  ADD COLUMN duplicated_from_risk_id INT(11) NULL
  , ADD COLUMN duplicated_at DATETIME NULL;
ALTER TABLE risks ADD INDEX idx_risks_duplicated_from (duplicated_from_risk_id);
```

Register trong `includes/upgrade.php` (`upgrade_from_20260789001`, release `20260790-001`). Không sửa dữ liệu Risk có sẵn.

---

## 12. Audit logging

- Trên **Risk mới**: `Risk ID "<new>" was duplicated from source risk "<source>" by username "<user>"` (kèm Source Risk ID/Code, New Risk ID/Code).
- Trên **Risk nguồn** (chỉ-đọc): `Risk duplicated to "<new>" by username "<user>"`.
- Lỗi kỹ thuật log qua `error_log` với tag `[DUPLICATE_RISK]` (không lộ SQL/chi tiết nhạy cảm cho người dùng).

---

## 13. Kiểm thử

`tests/risk_duplicate_test.php` (41 assertions) và `tests/audit_duplicate_risk_code.php` (38 assertions). Đã xác minh:

- **Keep team**: nguồn `KDL-1045` (team 53, center 11) → mới `KDL-1663` (team 53, center 11) — cùng prefix `KDL`, sequence mới.
- **Change team**: đổi sang team 1 (center 1) → mới `TTQTCNTT-1664` — prefix theo Center mới, **không** giữ `KDL`.
- Duplicate-of-duplicate: B.duplicated_from = A.id, C.duplicated_from = B.id, cả 3 mã khác nhau.
- Nguồn không đổi (risk row + scoring + controls giữ nguyên).
- Concurrency: 3 tiến trình song song → `KDL-1669/1670/1671` — 3 mã duy nhất.
- RBAC: unauthenticated bị từ chối; payload thiếu field bị reject.