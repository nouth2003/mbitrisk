# VRM — kiểm tra qua Docker và `.env`

Tài liệu này ghi lại các lệnh đã chạy để bù các bước kiểm tra còn thiếu (PHP syntax, DB, migration validate), dùng cấu hình từ file `.env` ở thư mục gốc repo (`/Users/code_prj/mbrisk/.env` trên máy phát triển).

## Bảo mật

- Không commit file `.env` lên git.
- Không dán mật khẩu hay giá trị nhạy cảm vào ticket/chat. Trong tài liệu chỉ nêu **tên biến** (`MYSQL_USER`, `MYSQL_PASSWORD`, …).

## Biến môi trường liên quan (từ `.env`)

Docker Compose đọc các biến như `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, `MYSQL_PORT`, `MYSQL_ROOT_PASSWORD`, `DOMAIN`, `NGINX_HTTP_PORT`, `NGINX_HTTPS_PORT`, `APP_URL` để khởi chạy `mbrisk-db`, `mbrisk-web`, `mbrisk-nginx`, v.v.

Luôn chạy lệnh compose từ thư mục gốc repo (nơi có `docker-compose.yml` và `.env`):

```bash
cd /path/to/mbrisk
docker compose --env-file .env <subcommand>
```

## Điều kiện tiên quyết

- Docker Desktop (hoặc Docker Engine) đang chạy.
- Stack đã `docker compose up` (ít nhất `mbrisk-db` và `mbrisk-web` healthy).

Kiểm tra nhanh:

```bash
cd /path/to/mbrisk
docker compose --env-file .env ps
```

## 1. Kiểm tra cú pháp PHP (toàn bộ `code-mbrisk/vrm`)

Trên host có thể không có `php`; image `mbrisk-web` mount mã nguồn tại `/var/www/simplerisk`. Lệnh sau chạy `php -l` cho mọi file `*.php` dưới `vrm/`:

```bash
cd /path/to/mbrisk
docker compose --env-file .env exec -T mbrisk-web sh -lc \
  'cd /var/www/simplerisk && find vrm -name "*.php" -print0 | xargs -0 -n1 php -l'
```

**Kết quả đã ghi nhận (lần chạy):** không có lỗi cú pháp trên các file sau (trích danh sách):

- `vrm/approval_workflow.php`
- `vrm/vendors.php`
- `vrm/includes/vrm_api_bootstrap.php`
- `vrm/includes/vrm_reporting_sql.php`
- `vrm/includes/vrm_risk_score.php`
- `vrm/includes/risk_template_tables.php`
- `vrm/vendor_risk_templates.php`
- `vrm/risk_template_tables.php`
- `vrm/vendor_risk_report.php`
- `vrm/api/vendor_risk_templates_api.php`
- `vrm/api/risk_items_api.php`
- `vrm/api/assessments_api.php`
- `vrm/api/approval_api.php`
- `vrm/api/vendors_api.php`
- `vrm/api/risk_template_tables_api.php`
- `vrm/api/reporting_api.php`
- `vrm/risk_assessment.php`

## 2. Kiểm tra kết nối MariaDB

Nạp `.env` trong shell rồi gọi client trong container `mbrisk-db`:

```bash
cd /path/to/mbrisk
set -a && source .env && set +a
docker compose --env-file .env exec -T mbrisk-db \
  mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e "SELECT 1 AS ok"
```

**Kết quả đã ghi nhận:** truy vấn thành công (`ok = 1`).

## 3. Migration runner — `validate`

Service `mbrisk-migration` dùng cùng biến DB từ `.env` và mặc định `MIGRATION_ACTION=validate`:

```bash
cd /path/to/mbrisk
docker compose --env-file .env run --rm mbrisk-migration
```

**Kết quả mong đợi:** kết nối DB thành công; bốn dòng kiểm tra (teams/rủi ro thiếu `center_id`, centers thiếu `prefix`, risks thiếu `risk_code`) chạy xong **không lỗi SQL**.

**Đã sửa (trước đây lỗi):** bước validate dùng nhầm bảng `review_cycle_centers` với cột `prefix` — bảng này trong schema SimpleRisk/MBRISK chỉ có `value`, `name`. Tiền tố trung tâm nằm ở bảng `centers` (cột `prefix`). Trong `docker-compose.yml`, truy vấn “Centers without prefix” đã được đổi thành `FROM centers WHERE prefix IS NULL OR prefix = ""`.

Nếu DB của bạn **chưa có** bảng `centers` (bản rất cũ), lệnh validate có thể báo bảng không tồn tại; khi đó cần nâng cấp schema (upgrade app hoặc import `database.sql` tương thích) trước.

## Ghi chú Docker Compose

Key `version` đã được bỏ khỏi `docker-compose.yml` để tránh cảnh báo obsolete trên Docker Compose v2+.

## Liên quan refactor VRM

- Bootstrap API: `vrm/includes/vrm_api_bootstrap.php` (API dùng chung; `risk_template_tables_api.php` giữ kiểm tra quyền riêng — xem comment trong file).
- Reporting SQL tái sử dụng: `vrm/includes/vrm_reporting_sql.php`, API: `vrm/api/reporting_api.php`.
- JS dùng chung: `js/simplerisk/vrm_helpers.js` (`VrmRiskUi`, `vrmDtAjaxDataSrc`), khai báo trong `header.php` và các trang VRM.

Tài liệu tổng quan tiếng Việt khác (nếu có): [VRM_README_VI.md](./VRM_README_VI.md).
