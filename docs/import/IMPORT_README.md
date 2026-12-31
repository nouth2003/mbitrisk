# IMPORT CONTROLS - HƯỚNG DẪN SỬ DỤNG

Hướng dẫn import Controls từ file Excel vào hệ thống SimpleRisk/MBRisk.

---

## 📋 TỔNG QUAN

Module Import Controls cho phép bạn import hàng loạt Controls từ file Excel vào hệ thống mà không cần nhập từng Control một.

### Tính năng
- ✅ Import từ file Excel (.xlsx, .xls) hoặc CSV (.csv)
- ✅ Hỗ trợ tất cả 17 trường thông tin của Control
- ✅ Validate dữ liệu trước khi import
- ✅ Tự động skip Control trùng lặp
- ✅ Báo cáo chi tiết kết quả import
- ✅ Hỗ trợ cả ID và Name cho dropdown fields
- ✅ Transaction-safe (rollback nếu có lỗi)

---

## 🚀 CÁCH SỬ DỤNG

### Bước 1: Truy cập trang Import

**URL:** `https://your-domain/governance/import_controls.php`

Hoặc từ menu:
```
Governance → Controls → Import Controls (nếu đã thêm vào menu)
```

### Bước 2: Download Template

1. Click button **"Download Template"** ở sidebar phải
2. Mở file Excel `Control_Import_Template.xlsx`
3. Xem 4 sheets:
   - **Control_Import_Template** - Sheet để nhập dữ liệu
   - **Hướng dẫn Import** - Hướng dẫn chi tiết
   - **Reference_Data** - Dữ liệu tham chiếu
   - **Validation_Rules** - Quy tắc validate

### Bước 3: Nhập dữ liệu vào Template

#### Mở sheet "Control_Import_Template"

**Header Row (Dòng 1):**
```
short_name | long_name | description | supplemental_guidance | control_owner | ...
```

**Dòng 2:** Mô tả ngắn gọn (có thể xóa)
**Dòng 3-4:** Dữ liệu mẫu (có thể xóa)
**Dòng 5+:** Nhập dữ liệu của bạn

#### Ví dụ dữ liệu:

| short_name | long_name | description | control_owner | control_class | ... |
|------------|-----------|-------------|---------------|---------------|-----|
| AC-1 | Access Control Policy | Policy for access control | admin | Technical | ... |
| AU-2 | Audit Events | System auditing | 1 | 1 | ... |

### Bước 4: Upload và Import

1. Lưu file Excel
2. Quay lại trang Import Controls
3. Click **"Choose File"** và chọn file Excel
4. Click **"Import Controls"**
5. Đợi quá trình xử lý (vài giây đến vài phút)
6. Xem kết quả import

---

## 📊 CẤU TRÚC TEMPLATE

### 17 Cột (theo thứ tự)

| # | Tên cột | Bắt buộc | Loại | Ví dụ |
|---|---------|----------|------|-------|
| 1 | short_name | **CÓ** | Text | AC-1, AU-2 |
| 2 | long_name | Không | Text | Access Control Policy |
| 3 | description | Không | Text | Full description... |
| 4 | supplemental_guidance | Không | Text | Additional guidance... |
| 5 | control_owner | Không | ID/Name | admin, 1 |
| 6 | control_class | Không | ID/Name | Technical, 1 |
| 7 | control_phase | Không | ID/Name | Planning, 1 |
| 8 | control_number | Không | Text | AC-1 |
| 9 | control_current_maturity | Không | ID | 2, 3, 4 |
| 10 | control_desired_maturity | Không | ID | 4, 5 |
| 11 | control_priority | Không | ID/Name | High, 1 |
| 12 | family | Không | ID/Name | Access Control, 1 |
| 13 | control_type | Không | IDs | 1, 1\|2, 1\|2\|3 |
| 14 | control_status | Không | 0/1 | 1 (Pass), 0 (Fail) |
| 15 | mitigation_percent | Không | 0-100 | 75 |
| 16 | framework_mappings | Không | Special | 1:AC-1\|2:NIST-AC-1 |
| 17 | asset_mappings | Không | Special | 3:101\|3:102 |

---

## 💡 ĐỊNH DẠNG ĐẶC BIỆT

### 1. Control Owner (Cột 5)

**Có thể điền:**
- User ID (số): `1`, `2`, `3`
- Username (text): `admin`, `user1`, `manager`
- Để trống: sẽ là "Unassigned"

**Ví dụ:**
```
admin
1
user@example.com
```

### 2. Dropdown Fields (Cột 6, 7, 10-12)

**Có thể điền:**
- ID (số): `1`, `2`, `3`
- Name (text): `Technical`, `High`, `Access Control`
- Để trống: sẽ là 0 hoặc default

**Ví dụ cho Control Class:**
```
Technical
1
Administrative
```

### 3. Control Type (Cột 13)

**Format:** Nhiều IDs phân cách bởi `|` (pipe)

**Ví dụ:**
```
1                    # 1 type
1|2                  # 2 types
1|2|3                # 3 types
```

### 4. Control Status (Cột 14)

**Giá trị:**
- `1` = Pass
- `0` = Fail
- Để trống = Pass (mặc định)

**Ví dụ:**
```
1
0
```

### 5. Mitigation Percent (Cột 15)

**Giá trị:** Số nguyên từ 0 đến 100

**Ví dụ:**
```
0
50
75
100
```

### 6. Framework Mappings (Cột 16)

**Format:** `FrameworkID:ReferenceName|FrameworkID:ReferenceName`

**Ví dụ:**
```
1:AC-1
1:AC-1|2:NIST-800-53-AC-1
1:AC-1|2:NIST-AC-1|3:ISO-27001-A.9.1.1
```

**Giải thích:**
- `1` = Framework ID
- `AC-1` = Reference Name trong framework đó
- `|` = Phân cách nhiều mappings

### 7. Asset Mappings (Cột 17)

**Format:** `MaturityID:AssetID|MaturityID:AssetID`

**Ví dụ:**
```
3:101
3:101|3:102
3:101|3:102|4:103
```

**Giải thích:**
- `3` = Maturity ID
- `101` = Asset ID
- `|` = Phân cách nhiều mappings

---

## ✅ QUY TẮC VALIDATION

### 1. Short Name (BẮT BUỘC)
- ❌ Không được để trống
- ❌ Không được trùng với Control đã tồn tại
- ✅ Tối đa 100 ký tự

### 2. Long Name
- ✅ Có thể để trống
- ✅ Tối đa 65,500 ký tự

### 3. Control Owner
- ✅ Có thể để trống (= Unassigned)
- ✅ Có thể dùng ID hoặc username
- ❌ Nếu không tìm thấy user = 0 (Unassigned)

### 4. Control Status
- ✅ Chỉ nhận 0 hoặc 1
- ✅ Để trống = 1 (Pass)

### 5. Mitigation Percent
- ✅ Phải từ 0 đến 100
- ✅ Giá trị vượt quá sẽ được adjust (0 hoặc 100)

### 6. Control Type
- ✅ Phải là số nguyên
- ✅ Nhiều giá trị phân cách bởi |
- ✅ Để trống = [1]

---

## 📈 KẾT QUẢ IMPORT

### Thành công

```
✓ Import completed: 25 controls imported, 0 skipped.
```

Sau đó redirect về trang Governance → Controls.

### Một phần thành công

```
✓ Import completed: 20 controls imported, 5 skipped.

Errors:
Row 3: Control 'AC-1' already exists
Row 7: short_name is required
Row 12: Control 'AU-2' already exists
... and 2 more errors.
```

### Thất bại hoàn toàn

```
✗ Import completed: 0 controls imported, 15 skipped.

Errors:
Row 3: short_name is required
Row 4: short_name is required
Row 5: Control 'AC-1' already exists
...
```

---

## 🔧 XỬ LÝ LỖI THƯỜNG GẶP

### Lỗi 1: "short_name is required"

**Nguyên nhân:** Cột short_name bị trống

**Giải pháp:**
- Điền giá trị vào cột short_name
- Không để trống dòng dữ liệu

### Lỗi 2: "Control 'XXX' already exists"

**Nguyên nhân:** Control với short_name này đã tồn tại

**Giải pháp:**
- Đổi short_name thành tên khác
- Hoặc xóa Control cũ trước khi import
- Script sẽ tự động skip dòng này

### Lỗi 3: "Invalid file format"

**Nguyên nhân:** File không đúng định dạng .xlsx, .xls, hoặc .csv

**Giải pháp:**
- Lưu file ở định dạng Excel (.xlsx)
- Không lưu ở định dạng .xlsm (macro)

### Lỗi 4: "Error uploading file"

**Nguyên nhân:** File quá lớn hoặc lỗi upload

**Giải pháp:**
- Kiểm tra kích thước file (max: theo php.ini)
- Upload lại
- Chia nhỏ file nếu quá lớn

### Lỗi 5: User/Dropdown không tìm thấy

**Nguyên nhân:** ID hoặc Name không tồn tại trong database

**Giải pháp:**
- Kiểm tra ID/Name có đúng không
- Xem sheet "Reference_Data" trong template
- Tạo user/dropdown value trước khi import

---

## 🎯 BEST PRACTICES

### 1. Chuẩn bị dữ liệu

✅ **DO:**
- Chuẩn bị dữ liệu đầy đủ trước khi import
- Kiểm tra ID của users, frameworks, assets
- Sử dụng dữ liệu mẫu làm reference
- Test với 1-2 dòng trước khi import hàng loạt

❌ **DON'T:**
- Import trực tiếp dữ liệu chưa validate
- Skip việc kiểm tra template format
- Import quá nhiều dòng một lúc (>100)

### 2. Import dữ liệu

✅ **DO:**
- Backup database trước khi import lớn
- Import từng batch nhỏ (20-50 controls)
- Test import trên môi trường dev trước
- Xem log kết quả sau mỗi lần import

❌ **DON'T:**
- Import trực tiếp production
- Bỏ qua error messages
- Import nhiều lần cùng dữ liệu

### 3. Sau import

✅ **DO:**
- Kiểm tra Controls đã được import
- Verify dữ liệu đúng không
- Test tính năng với Controls mới
- Document những thay đổi

❌ **DON'T:**
- Bỏ qua việc verify
- Tin tưởng 100% vào automation

---

## 📝 VÍ DỤ HOÀN CHỈNH

### File Excel mẫu (3 Controls):

```
short_name | long_name | description | control_owner | control_class | ...
-----------|-----------|-------------|---------------|---------------|-----
AC-1 | Access Control Policy | The organization develops... | admin | Technical | Planning | AC-1 | 2 | 4 | High | Access Control | 1|2 | 1 | 75 | 1:AC-1|2:NIST-AC-1 | 3:101
AU-2 | Audit Events | The organization determines... | user1 | 1 | Implementation | AU-2 | 3 | 5 | | 2 | 1 | 0 | 50 | | 
CM-1 | Config Management | Configuration management... | | Administrative | | CM-1 | | | Medium | | 1|3 | 1 | 100 | 1:CM-1 | 3:101|3:102
```

### Kết quả sau import:

✅ **3 Controls imported:**
1. AC-1 - Access Control Policy
   - Owner: admin
   - Class: Technical
   - Framework mappings: 2
   - Asset mappings: 1
   
2. AU-2 - Audit Events
   - Owner: user1
   - Class: (ID 1)
   - No mappings
   
3. CM-1 - Config Management
   - Owner: Unassigned
   - Class: Administrative
   - Asset mappings: 2

---

## 🛠️ TECHNICAL DETAILS

### Dependencies

- PHP 7.4+
- PhpSpreadsheet library (via Composer)
- MySQL/MariaDB database
- SimpleRisk framework

### Database Tables

Script insert vào các tables:
- `framework_controls` - Main control data
- `framework_control_type_mappings` - Control types
- `framework_control_mappings` - Framework mappings
- `framework_control_to_assets` - Asset mappings

### Transaction Safety

Script sử dụng database transaction:
- BEGIN TRANSACTION
- INSERT all controls
- COMMIT (nếu thành công)
- ROLLBACK (nếu có lỗi nghiêm trọng)

---

## 📞 HỖ TRỢ

### Log Files

Xem log chi tiết:
```bash
# Application logs
tail -f /var/log/apache2/error.log
tail -f /root/mbrisk/code-mbrisk/custom_debug.log

# Database logs
docker logs mbrisk-db
```

### Debug Mode

Bật debug trong file import:
```php
// At the top of import_controls.php
error_reporting(E_ALL);
ini_set('display_errors', 1);
```

### Contact

Nếu gặp vấn đề không giải quyết được:
1. Kiểm tra log files
2. Verify template format
3. Test với dữ liệu mẫu
4. Contact system administrator

---

**Created:** 2025-10-25  
**Version:** 1.0  
**Location:** `/root/mbrisk/code-mbrisk/governance/import_controls.php`  
**Template:** `/root/Control_Import_Template.xlsx`


