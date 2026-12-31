# CẤU TRÚC HỆ THỐNG MBRISK (ENTERPRISE RISK MANAGEMENT)

## 1. TỔNG QUAN

**MBRisk** là hệ thống Quản lý Rủi ro Doanh nghiệp (Enterprise Risk Management - ERM) được xây dựng trên nền tảng **SimpleRisk** - một giải pháp mã nguồn mở viết bằng PHP.

- **Technology Stack**: PHP, MySQL/MariaDB, JavaScript, Bootstrap
- **License**: Mozilla Public License 2.0
- **Cơ sở dữ liệu**: MariaDB (host: mbrisk-db, db: mbriskdata)
- **Phiên bản**: SimpleRisk-based with custom branding "MBIT Risk Management"

---

## 2. CẤU TRÚC THƯ MỤC CHÍNH

```
code-mbrisk/
├── index.php              # Trang đăng nhập/landing page
├── head.php               # Header HTML
├── header.php             # Header với navigation
├── footer.php             # Footer
├── sidebar.php            # Menu sidebar chính
├── account/               # Module tài khoản người dùng
│   ├── profile.php
│   ├── change_password.php
│   └── mfa.php            # Multi-Factor Authentication
├── admin/                 # Module quản trị hệ thống (40+ files)
│   ├── user_management.php
│   ├── role_management.php
│   ├── assessments.php
│   ├── configure_risk_formula.php
│   ├── encryption.php
│   ├── authentication.php
│   ├── api.php
│   ├── upgrade.php
│   └── ... (nhiều file config khác)
├── api/                   # API endpoints
│   ├── index.php
│   ├── my_risks_data.php
│   ├── my_dynamic_risks.php
│   └── v2/                # API v2
├── assessments/           # Module đánh giá
│   ├── questionnaires.php
│   ├── questionnaire_templates.php
│   ├── questionnaire_results.php
│   └── ...
├── management/            # Module quản lý rủi ro
│   ├── view.php           # Xem chi tiết rủi ro
│   ├── plan_mitigations.php
│   ├── review_risks.php
│   ├── management_review.php
│   └── ...
├── reports/               # Module báo cáo (50+ files)
│   ├── dashboard.php
│   ├── dynamic_risk_report.php
│   ├── graphical_risk_analysis.php
│   └── ...                # Perf: docs/risk-management/REPORTS_PERFORMANCE_PRECOMPUTED_SCORES.md
├── governance/            # Module quản trị
│   ├── index.php
│   ├── review_cycles.php
│   ├── document_exceptions.php
│   └── ...
├── compliance/            # Module tuân thủ
│   ├── audit_initiation.php
│   ├── active_audits.php
│   ├── past_audits.php
│   └── ...
├── incidents/             # Module quản lý sự cố
│   ├── index.php
│   ├── configure.php
│   └── reporting.php
├── vulnerabilities/       # Module quản lý lỗ hổng
│   ├── index.php
│   └── configure.php
├── artificial_intelligence/ # AI recommendations UI (external LLM output)
├── includes/              # Core libraries (60+ files)
│   ├── artificial_intelligence.php  # ClaudeAPIClient, org context, recommendation pipeline
│   ├── ce_ai/             # (planned) Multi-provider AI layer — see docs/AI_MULTI_PROVIDER_REFACTOR.md
│   ├── config.php         # Cấu hình database
│   ├── functions.php      # Hàm core
│   ├── authenticate.php    # Xác thực
│   ├── display.php        # Hiển thị
│   ├── alerts.php         # Thông báo
│   ├── permissions.php    # Phân quyền
│   ├── api.php           # Core API functions
│   └── ...
├── config/                # Thư mục cấu hình
├── css/                   # Stylesheets
├── js/                    # JavaScript files
├── scss/                  # SCSS stylesheets
├── images/                # Hình ảnh
├── languages/             # Ngôn ngữ (i18n)
├── uploads/               # File uploads
├── vendor/                # Third-party dependencies
└── extras/                # Plugins/Extensions
```

---

## 3. CƠ SỞ DỮ LIỆU (DATABASE)

Hệ thống sử dụng **MariaDB** với các bảng chính:

### 3.1. Quản lý Users & Authentication
- `user` - Tài khoản người dùng
- `user_roles` - Vai trò người dùng
- `permissions` - Phân quyền

### 3.2. Quản lý Rủi ro (Risk Management)
- `risks` - Danh sách rủi ro
- `risk_scoring` - Chấm điểm rủi ro
- `risk_categories` - Phân loại rủi ro
- `risk_levels` - Mức độ rủi ro

### 3.3. Đánh giá (Assessments)
- `assessment_questions` - Câu hỏi đánh giá
- `assessment_answers` - Câu trả lời
- `assessment_scoring` - Chấm điểm đánh giá

### 3.4. CVSS Scoring
- `CVSS_scoring` - Dữ liệu tính điểm CVSS

### 3.5. Assets & Compliance
- `assets` - Tài sản
- `asset_groups` - Nhóm tài sản
- `compliance` - Tuân thủ

---

## 4. CÁC MODULE CHÍNH

### 4.1. Authentication & Security
- Đăng nhập với username/password
- Multi-Factor Authentication (MFA)
- Session management (database-backed)
- Password policies
- Account lockout
- HTTPS enforcement

### 4.2. Risk Management
- Tạo/cập nhật/xóa rủi ro
- Phân loại rủi ro (categories)
- Đánh giá rủi ro (scoring methods: Classic, CVSS, DREAD, OWASP)
- Lập kế hoạch giảm thiểu (mitigation planning)
- Review rủi ro định kỳ

### 4.3. Assessments
- Questionnaire templates
- Assessment workflows
- Question banks (NIST 800-53, PCI DSS, HIPAA, etc.)
- Scoring and reporting

### 4.4. Reporting & Analytics
- Dynamic risk reports
- Dashboard
- Graphical analysis
- Export (XLSX, PDF)

### 4.5. Governance
- Review cycles
- Document management
- Exception handling

### 4.6. Compliance
- Audit management
- Compliance frameworks support
- Testing & validation

### 4.7. Incidents
- Incident reporting
- Incident tracking
- Response management

### 4.8. Vulnerabilities
- Vulnerability tracking
- CVE lookup integration

---

## 5. CẤU HÌNH HỆ THỐNG

### Database Configuration (`includes/config.php`)
```php
DB_HOSTNAME = 'mbrisk-db'
DB_PORT = '3306'
DB_USERNAME = 'mbriskuser'
DB_DATABASE = 'mbriskdata'
USE_DATABASE_FOR_SESSIONS = 'true'
SIMPLERISK_INSTALLED = 'true'
```

### Security Features
- HTTPS enforcement (force-https-setting.php)
- Security headers
- SQL injection protection
- XSS protection (Laminas Escaper)
- CSRF protection
- Password encryption

---

## 6. USER ROLES & PERMISSIONS

Các vai trò trong hệ thống:
- **Admin** - Quản trị viên
- **Risk Manager** - Quản lý rủi ro
- **Risk Analyst** - Phân tích rủi ro
- **User** - Người dùng thường
- **Guest** - Khách

---

## 7. API

Hệ thống cung cấp REST API tại `/api/`:
- `/api/my_risks_data.php` - Lấy danh sách rủi ro của user
- `/api/my_dynamic_risks.php` - Dynamic risk data
- `/api/v2/documentation.php` - API v2 documentation

---

## 8. CÁC FILE QUẢN TRỊ TRONG `/admin/`

| File | Chức năng |
|------|-----------|
| `user_management.php` | Quản lý người dùng |
| `role_management.php` | Quản lý vai trò |
| `assessments.php` | Quản lý đánh giá |
| `configure_risk_formula.php` | Cấu hình công thức tính rủi ro |
| `encryption.php` | Mã hóa dữ liệu |
| `authentication.php` | Xác thực |
| `api.php` | Cấu hình API |
| `upgrade.php` | Nâng cấp hệ thống |
| `importexport.php` | Import/Export dữ liệu |
| `announcements.php` | Thông báo |
| `notification.php` | Cấu hình thông báo |
| `review_settings.php` | Cài đặt review |

---

## 9. CẤU TRÚC DATABASE CHI TIẾT

### Các bảng chính trong hệ thống:

| Tên bảng | Mô tả |
|----------|-------|
| `user` | Thông tin người dùng |
| `user_roles` | Vai trò của người dùng |
| `permissions` | Phân quyền |
| `risks` | Danh sách rủi ro |
| `risk_scoring` | Điểm rủi ro |
| `risk_categories` | Phân loại rủi ro |
| `risk_levels` | Mức độ rủi ro |
| `assets` | Tài sản |
| `asset_groups` | Nhóm tài sản |
| `assessment_questions` | Câu hỏi đánh giá |
| `assessment_answers` | Câu trả lời đánh giá |
| `assessment_scoring` | Điểm đánh giá |
| `CVSS_scoring` | Dữ liệu CVSS |
| `compliance` | Dữ liệu tuân thủ |
| `audit_trail` | Nhật ký kiểm toán |

---

Hệ thống MBRisk là một ứng dụng web hoàn chỉnh để quản lý rủi ro doanh nghiệp với đầy đủ các tính năng từ đăng nhập, quản lý rủi ro, đánh giá, báo cáo đến quản trị hệ thống.

