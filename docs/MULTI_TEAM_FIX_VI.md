# Tài liệu: Khắc phục vấn đề Multi-Team cho Tạo Mã Rủi ro Chuẩn

## Tổng quan

Tài liệu này mô tả quá trình khắc phục vấn đề multi-team để đảm bảo tạo mã rủi ro (risk_code) đúng chuẩn theo prefix của trung tâm (center).

## Vấn đề

Trước đây, rủi ro có thể thuộc nhiều team thông qua bảng `risk_to_team`. Điều này gây ra vấn đề khi tạo mã rủi ro vì:
- Không xác định được team chính để lấy prefix
- Mã rủi ro có thể không nhất quán
- Quy trình RBAC và Approval có thể bị xung đột

## Giải pháp

Chuyển sang cấu trúc:
- **Team chính (Primary Team)**: Lưu trong `risks.team_id` (bắt buộc, đơn)
- **Team liên quan (Related Teams)**: Lưu trong bảng `risk_team_relations` (tùy chọn, nhiều)

## Các Giai đoạn Thực hiện

### PHASE 1: Sửa cấu trúc rủi ro
**Trạng thái:** ✓ HOÀN THÀNH

- Đảm bảo `risks.team_id` là đơn và bắt buộc (NOT NULL)
- Đảm bảo `risks.center_id` là bắt buộc (NOT NULL)

*Kết quả:* Cấu trúc đã đúng từ trước.

### PHASE 2: Tạo bảng quan hệ tùy chọn
**Trạng thái:** ✓ HOÀN THÀNH

Tạo bảng `risk_team_relations` để lưu team liên quan:

```sql
CREATE TABLE risk_team_relations (
    risk_id INT NOT NULL,
    team_id INT NOT NULL,
    relation_type ENUM('RELATED', 'CONTRIBUTING', 'AFFECTED') DEFAULT 'RELATED',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (risk_id, team_id),
    FOREIGN KEY (risk_id) REFERENCES risks(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE CASCADE
);
```

### PHASE 3: Cập nhật UI
**Trạng thái:** ⏳ PENDING (Ưu tiên trung bình)

- Thay đổi trường team: từ multi-select → single-select (TEAM CHÍNH)
- Thêm trường: "Related Teams" (multi-select, tùy chọn)

*Lưu ý:* Cần cập nhật form tạo/sửa rủi ro.

### PHASE 4: Cập nhật logic lưu
**Trạng thái:** ⏳ PENDING (Ưu tiên trung bình)

- Lưu `risks.team_id` = team chính
- Lưu các team liên quan vào `risk_team_relations`

### PHASE 5: Logic tạo prefix
**Trạng thái:** ✓ HOÀN THÀNH

- Prefix lấy từ center của team chính
- Mã rủi ro: `PREFIX-ID`

*Logic hiện tại đã đúng:*
```sql
UPDATE risks r
JOIN centers c ON r.center_id = c.id
SET r.risk_code = CONCAT(c.prefix, '-', r.id)
```

### PHASE 6: Di chuyển dữ liệu cũ
**Trạng thái:** ✓ HOÀN THÀNH

**Dữ liệu di chuyển:**
- 1 rủi ro (ID: 5495) có 3 teams
- Team chính: team_id 2 (Phòng Quản lý RR&TT - CIO)
- Teams liên quan được chuyển sang `risk_team_relations`:
  - team_id 3 (Phòng Quản lý đầu tư và đối tác - CIO)
  - team_id 4 (Phòng BA Khách hàng Số - BA)

**Kết quả:**
- 2 team liên quan đã được chuyển sang bảng quan hệ
- Team chính được giữ nguyên trong `risks.team_id`

### PHASE 7: Validation
**Trạng thái:** ✓ HOÀN THÀNH

**Kết quả validation:**
- ✓ RISKS WITHOUT TEAM_ID: 0 PASS
- ✓ RISKS WITHOUT CENTER_ID: 0 PASS
- ✓ RISKS WITHOUT RISK_CODE: 0 PASS
- ✓ CENTERS WITHOUT PREFIX: 0 PASS
- ✓ RISK CODE FORMAT CHECK: 0 PASS
- ✓ PREFIX MISMATCH CHECK: 0 PASS

**Thống kê hiện tại:**
- Tổng rủi ro: 5
- Rủi ro có Team ID: 5
- Rủi ro có Center ID: 5
- Rủi ro có Risk Code: 5
- Center có Prefix: 11
- Quan hệ Team-Rủi ro: 2

## Cấu trúc Database

### Bảng `risks` (đã có)
```sql
CREATE TABLE risks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subject LONGTEXT NOT NULL,
    team_id INT NOT NULL,           -- Team chính (bắt buộc)
    center_id INT NOT NULL,         -- Center từ team chính
    risk_code VARCHAR(50) NULL,     -- Mã rủi ro: PREFIX-ID
    ...
);
```

### Bảng `risk_team_relations` (mới)
```sql
CREATE TABLE risk_team_relations (
    risk_id INT NOT NULL,
    team_id INT NOT NULL,
    relation_type ENUM('RELATED', 'CONTRIBUTING', 'AFFECTED') DEFAULT 'RELATED',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (risk_id, team_id),
    FOREIGN KEY (risk_id) REFERENCES risks(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE CASCADE
);
```

### Bảng `centers` (đã có từ trước)
```sql
CREATE TABLE centers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255),
    prefix VARCHAR(20) UNIQUE NULL,  -- Prefix cho tạo mã rủi ro
    director_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

## Kết quả Đạt được

### Trước khi sửa:
- Rủi ro có thể thuộc nhiều team (không rõ team chính)
- Prefix có thể không nhất quán
- RBAC và Approval có thể xung đột

### Sau khi sửa:
- ✓ Rủi ro luôn có 1 team chính rõ ràng
- ✓ Prefix luôn đúng theo center của team chính
- ✓ RBAC hoạt động chuẩn
- ✓ Không có xung đột trong approval
- ✓ Team liên quan vẫn được lưu để tham khảo

## Files Tạo ra

1. `/docs/multiteam_phase2_create_relation_table.sql` - Tạo bảng quan hệ
2. `/docs/multiteam_phase6_migrate_data.sql` - Di chuyển dữ liệu cũ
3. `/docs/multiteam_phase7_validation.sql` - Validation kết quả

## Công việc Cần làm Tiếp theo (Ưu tiên trung bình)

### PHASE 3: Cập nhật UI
Cần cập nhật form tạo/sửa rủi ro:
- Thay đổi team field từ multi-select → single-select
- Thêm field "Related Teams" (multi-select)

### PHASE 4: Cập nhật logic lưu
Cập nhật logic khi lưu rủi ro:
- Lưu team chính vào `risks.team_id`
- Lưu teams liên quan vào `risk_team_relations`

## Lưu ý Quan trọng

1. **Team chính là bắt buộc**: Mỗi rủi ro phải có 1 team chính để xác định prefix
2. **Prefix lấy từ center**: Prefix được tạo từ center của team chính, không phải từ team liên quan
3. **Dữ liệu cũ đã di chuyển**: Các team liên quan từ rủi ro cũ đã được chuyển sang bảng quan hệ
4. **UI cần cập nhật**: Để người dùng có thể chọn team chính và team liên quan một cách rõ ràng

## Tóm tắt

Các giai đoạn ưu tiên cao đã hoàn thành thành công:
- ✓ Cấu trúc database đúng
- ✓ Bảng quan hệ đã tạo
- ✓ Logic prefix đã đúng
- ✓ Dữ liệu cũ đã di chuyển
- ✓ Validation toàn bộ PASS

Hệ thống đã sẵn sàng cho RBAC với tạo mã rủi ro chuẩn theo prefix của center. Các cập nhật UI (PHASE 3-4) có thể thực hiện sau khi thuận tiện.
