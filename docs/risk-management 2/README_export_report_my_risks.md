# Hướng dẫn sử dụng file export_report_my_risks.php

## Tổng quan

File `export_report_my_risks.php` là file export rủi ro tùy chỉnh, được tạo ra từ file `export_dynamic_my_risks_xlsx.php` gốc với các cải tiến sau:

- **32 trường thông tin** theo đúng thứ tự yêu cầu
- **Tên cột tiếng Việt** thân thiện với người dùng
- **Risk Code format** (prefix + ID) thay vì chỉ ID + 1000
- **Hỗ trợ đa ngôn ngữ** cho các trường CIA và Classic

## Các trường thông tin được export (32 trường)

File export dữ liệu theo đúng thứ tự sau:

| STT | Tên trường | Mô tả | Database field |
|------|-------------|----------|---------------|
| 1 | ID | Mã định danh rủi ro (prefix + ID) | `id` (hiển thị `risk_code`) |
| 2 | Tên Rủi ro | Tên tiêu đề của rủi ro | `subject` |
| 3 | Mô tả chi tiết về rủi ro | Mô tả chi tiết, đánh giá rủi ro | `risk_assessment` |
| 4 | Tài sản bị ảnh hưởng | Danh sách các tài sản bị ảnh hưởng | `affected_assets` |
| 5 | Mức độ tác động ban đầu | Mức độ tác động theo phương pháp Classic | `CLASSIC_impact` |
| 6 | Khả năng xảy ra ban đầu | Khả năng xảy ra theo phương pháp Classic | `CLASSIC_likelihood` |
| 7 | Rủi ro ban đầu | Điểm rủi ro ban đầu được tính toán | `calculated_risk` |
| 8 | Danh mục Mối nguy | Phân loại mối nguy/threat mapping | `risk_mapping` |
| 9 | Nguồn gốc Rủi ro | Nguồn gốc phát sinh rủi ro | `source` |
| 10 | Nhóm Rủi ro | Nhóm chịu trách nhiệm rủi ro | `team` |
| 11 | Nơi/Địa Điểm | Địa điểm liên quan đến rủi ro | `location` |
| 12 | Chủ sở hữu Rủi ro | Người chịu trách nhiệm chính | `owner` |
| 13 | Quản lý của chủ sở hữu Rủi ro | Quản lý trực tiếp của chủ sở hữu | `manager` |
| 14 | Các bên liên quan khác | Các bên liên quan khác | `additional_stakeholders` |
| 15 | Tính bảo mật | Tác động đến tính bảo mật | `confidentiality_impact` |
| 16 | Tính toàn vẹn | Tác động đến tính toàn vẹn dữ liệu | `integrity_impact` |
| 17 | Tính sẵn sàng | Tác động đến tính sẵn sàng hệ thống | `availability_impact` |
| 18 | Tham chiếu tới ID bên ngoài | ID tham chiếu từ hệ thống khác | `reference_id` |
| 19 | Số kiểm soát | Số kiểm soát liên quan | `control_number` |
| 20 | Các ghi chép thêm | Ghi chú bổ sung | `additional_notes` |
| 21 | Mức độ ảnh hưởng hiện tại | Mức độ tác động hiện tại | `current_impact` |
| 22 | Khả năng xảy ra hiện tại | Khả năng xảy ra hiện tại | `current_likelihood` |
| 23 | Rủi ro hiện tại | Điểm rủi ro hiện tại | `current_risk` |
| 24 | Giải pháp hiện tại | Các giải pháp đang áp dụng | `current_solution` |
| 25 | Chiến lược hoạch định | Chiến lược giảm thiểu | `planning_strategy` |
| 26 | Tác Động Mục Tiêu | Mức độ tác động mục tiêu | `target_impact` |
| 27 | Khả Năng Mục Tiêu | Khả năng xảy ra mục tiêu | `target_likelihood` |
| 28 | Rủi ro kỳ vọng | Điểm rủi ro kỳ vọng sau giảm thiểu | `residual_risk_new` |
| 29 | Chịu trách nhiệm giảm thiểu | Người chịu trách nhiệm giảm thiểu | `mitigation_owner` |
| 30 | Nhóm thực hiện | Nhóm thực hiện giảm thiểu | `mitigation_team` |
| 31 | Yêu cầu an ninh | Các yêu cầu an ninh liên quan | `security_requirements` |
| 32 | Khuyến nghị về an ninh | Các khuyến nghị an ninh | `security_recommendations` |

## Cách sử dụng

### 1. Truy cập file
File được đặt tại: `/reports/dynamic/export_report_my_risks.php`

### 2. Gọi API
Sử dụng POST request để gọi file export:

```http
POST /reports/dynamic/export_report_my_risks.php
Content-Type: application/x-www-form-urlencoded

Parameters:
- status: 0 (Open), 1 (Closed), 2 (All)
- sort: 0 (mặc định)
- group: 0 (mặc định)
- columnFilters: [] (optional)
```

### 3. Kết quả trả về
- **Content-Type**: `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`
- **File name**: `my_risks_YYYY-MM-DD_HHMMSS.xlsx`
- **Format**: Excel XLSX với 32 cột theo đúng thứ tự

## Các tính năng đặc biệt

### 1. Risk Code Format
- **Ưu tiên 1**: Hiển thị `risk_code` từ database (ví dụ: "SEC-001")
- **Fallback**: Hiển thị ID + 1000 (ví dụ: "1001")
- **Cấu trúc**: `{PREFIX}-{ID}` trong đó PREFIX từ bảng `risk_prefixes`

### 2. Hỗ trợ đa ngôn ngữ
- **Tiếng Việt**: Tên cột hiển thị tiếng Việt
- **Tiếng Anh**: Fallback sang tiếng Anh nếu không có translation
- **Dynamic**: Tự động theo ngôn ngữ đang chọn trong session

### 3. CIA Fields (không có prefix)
- **confidentiality_impact**: "Tính bảo mật" / "Confidentiality"
- **integrity_impact**: "Tính toàn vẹn" / "Integrity"  
- **availability_impact**: "Tính sẵn sàng" / "Availability"

### 4. Classic Fields (không có prefix)
- **CLASSIC_impact**: "Mức độ tác động ban đầu" / "Impact"
- **CLASSIC_likelihood**: "Khả năng xảy ra ban đầu" / "Likelihood"

### 5. Data Processing
- **Preloading**: Tải trước dữ liệu liên quan (assets, teams, locations, etc.)
- **Chunking**: Xử lý theo chunk 1000 records để tối ưu performance
- **Filtering**: Hỗ trợ lọc dữ liệu theo nhiều tiêu chí
- **Validation**: Validate và sanitize tất cả dữ liệu output

## Cấu trúc kỹ thuật

### Dependencies
- PHP 7.4+
- PhpSpreadsheet library
- Database connection (PDO)
- Session management
- Language files

### Security
- **Session validation**: Kiểm tra quyền truy cập người dùng
- **Input sanitization**: Làm sạch tất cả input parameters
- **SQL injection protection**: Sử dụng prepared statements
- **XSS protection**: HTML entity decoding và strip tags

### Error Handling
- **Debug mode**: Hỗ trợ debug với `?debug=1`
- **Error logging**: Ghi log lỗi vào file
- **Graceful fallback**: Fallback khi không tìm thấy dữ liệu

## File liên quan

1. **File gốc**: `/reports/dynamic/export_dynamic_my_risks_xlsx.php`
2. **Functions**: `/includes/cloned_functions.php` (function `get_my_risks_with_filters_cloned`)
3. **Language files**: `/languages/vi/lang.vi.php`, `/languages/en/lang.en.php`
4. **Display functions**: `/includes/display.php` (function `get_label_by_risk_field_name`)

## Lưu ý quan trọng

1. **Thứ tự cột**: Luôn cố định theo 32 trường đã định nghĩa
2. **Tên cột**: Hiển thị tiếng Việt, fallback tiếng Anh
3. **Risk Code**: Cần có field `risk_code` trong database query
4. **Performance**: File được tối ưu cho large dataset
5. **Compatibility**: Tương thích với existing database schema

## Ví dụ output

Khi export thành công, file Excel sẽ có cấu trúc:

| ID | Tên Rủi ro | Mô tả chi tiết về rủi ro | Tài sản bị ảnh hưởng | ... | Khuyến nghị về an ninh |
|-----|-------------|---------------------------|----------------------|-----|----------------------|
| SEC-001 | Rủi ro an ninh mạng | Mô tả chi tiết... | Server, Database | ... | Cập nhật firewall... |
| FIN-015 | Rủi ro tài chính | Mô tả chi tiết... | Hệ thống tài chính | ... | Kiểm soát giao dịch... |

## Contact và Support

Nếu có vấn đề hoặc cần tùy chỉnh thêm:
1. Kiểm tra error log: `simplerisk_export_my_risks_xlsx_error.log`
2. Bật debug mode: Thêm `?debug=1` vào URL
3. Kiểm tra permissions: Đảm bảo user có quyền truy cập rủi ro
