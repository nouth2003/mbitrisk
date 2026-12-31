# 05 — BACKUP & RESTORE DRILL READINESS RUNBOOK (WORKSTREAM 4)

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu thực tế:** `docker-compose.yml`, `backup-for-vps.sh`, `code-mbrisk/docs/go-live-closure/G0/GO_LIVE_G0_BASELINE_AUDIT.md`, `G1/GO_LIVE_G1_BACKUP_RESTORE_DRILL.md`, `G1/evidence/g1_validate_restore.php`, `G2/`.  
**Trạng thái thực thi:** **`NOT EXECUTED IN THIS SESSION`** — Tài liệu hướng dẫn chuẩn bị cho DBA/Operator; **KHÔNG** chạy backup/restore khi chưa xác nhận rõ môi trường, tài khoản được phép, đích restore cô lập và dung lượng đĩa trống. **Tuyệt đối không restore đè lên `mbriskdata`**, và **không coi việc tạo file backup là bằng chứng restore drill thành công**.

---

## 1. Xác định Database, Container & Môi trường (`docker-compose.yml` & `G0`/`G1`)

| Thành phần | Giá trị xác minh từ Repo | Ghi chú vận hành |
| :--- | :--- | :--- |
| **DB Container** | `mbrisk-db` (`mariadb:10.11`, live `10.11.16-MariaDB`) | Data bind: `./db_data:/var/lib/mysql` |
| **Web Container** | `mbrisk-web` (PHP `8.3.30`, `RBAC_UNIFIED_STRICT=true`, `RBAC_MODEL_FROZEN=true`) | Bind: `./code-mbrisk:/var/www/simplerisk` |
| **Shared Business DB** | `mbriskdata` | **CHỈ ĐỌC khi backup; CẤM restore đè** |
| **Isolated Restore Target** | `mbrisk_restore_drill` (tài khoản cô lập `mbrisk_restore@%` chỉ có quyền trên `mbrisk_restore_drill.*`) | Dùng riêng cho Restore Drill (M0 / Gate B) |
| **Isolated Test DB** | `mbrisk_test123` (`14.34 MB`, guarded bởi `test_db_guard()`) | Dùng riêng cho Dev/Test sau Gate E |
| **UAT DB** | `mbrisk_uat` (có thư mục tại `db_data/mbrisk_uat/`) | Dùng riêng cho Staging/UAT |

---

## 2. Dung lượng Database, Lưu trữ & Các rủi ro vận hành đã phát hiện (`G0`/`G1`/`G2`)

- **Dung lượng DB (`G0:L43-L45`, `G1:L8`):**
  - `mbriskdata`: **`295.13 MB`** (file SQL dump thô ≈ **`197 MB`** / `206.9 MB`).
  - `mbrisk_restore_drill` (sau G1): **`249.72 MB`**.
  - Thư mục `backups/`: **`43` file `*.tar.gz`** tổng **`2.5 GB`** (trung bình `60.8 MB`/file).
- **4 cảnh báo rủi ro bắt buộc khắc phục trước khi chạy M0 Backup/Restore:**
  1. **Dung lượng đĩa trống (`G0`):** Host từng ghi nhận chỉ còn **`3.2 GiB` trống (`99%` đầy)** — **BẮT BUỘC** chạy `df -h` kiểm tra tối thiểu `>= 5 GiB` trống (hoặc dùng ổ đĩa ngoài/off-host) trước khi dump và restore.
  2. **Nguy cơ ghi đè từ `backup-for-vps.sh` (`G2:L122-L133`):** Script `backup-for-vps.sh:90-99` dùng cờ `--databases "$MYSQL_DATABASE"`, chèn trực tiếp lệnh `CREATE DATABASE mbriskdata; USE mbriskdata;` vào file SQL! Nếu import trực tiếp vào server sẽ **ghi đè DB đang chạy**. **BẮT BUỘC dùng lệnh `mariadb-dump` KHÔNG có cờ `--databases` dưới đây.**
  3. **Lỗi View DEFINER `F-G1-01` (`G1:L243-L259`):** Cả 7 views đều dùng `DEFINER=mbriskuser@% SQL SECURITY DEFINER`. Khi restore vào schema khác tên (`mbrisk_restore_drill`), truy vấn view sẽ báo lỗi MySQL `1356` trừ khi cấp `GRANT SELECT, SHOW VIEW ON mbrisk_restore_drill.* TO 'mbriskuser'@'%'`.
  4. **Thiếu PITR & RTO/RPO (`G2:L15-L31`):** `log_bin = OFF` (không có Point-in-Time Recovery), `backup_auto` thất bại do thiếu `backup_path`, và RTO/RPO đang là `NOT DEFINED` (`C-G1-2`).

---

## 3. Quy trình 5 bước chuẩn cho DBA / Operator (Gate B — Migration 0)

### Bước 1 — Kiểm tra dung lượng đĩa & chụp `CHECKSUM TABLE` nguồn (Read-Only)
```bash
df -h /Users/code_prj/mbrisk
docker exec mbrisk-db mariadb -u root -p -e "
SELECT table_schema, ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb, COUNT(*) AS tables
FROM information_schema.tables
WHERE table_schema IN ('mbriskdata','mbrisk_restore_drill','mbrisk_test123')
GROUP BY table_schema;
"
```

### Bước 2 — Chạy `mariadb-dump` an toàn (KHÔNG `--databases`, KHÔNG `USE mbriskdata`)
```bash
TS=$(date +%Y%m%d_%H%M%S)
BACKUP_FILE="backups/cm_m0_pre_migration_mbriskdata_${TS}.sql"

docker exec mbrisk-db mariadb-dump \
  --single-transaction \
  --routines \
  --triggers \
  --events \
  --hex-blob \
  -u root -p mbriskdata > "${BACKUP_FILE}"

# Tạo checksum SHA-256 làm bằng chứng bất biến
shasum -a 256 "${BACKUP_FILE}" > "${BACKUP_FILE}.sha256"
```

### Bước 3 — Kiểm tra toàn vẹn file Backup trước khi Restore
```bash
# 1. Kiểm tra kích thước (> 150 MB) và dòng kết thúc chuẩn
ls -lh "${BACKUP_FILE}"
tail -n 5 "${BACKUP_FILE}"   # Bắt buộc thấy: "-- Dump completed on ..."

# 2. BẮT BUỘC xác nhận 0 lệnh CREATE DATABASE / USE mbriskdata (chống ghi đè DB live!)
grep -Eic "^(CREATE DATABASE|USE \`?mbriskdata)" "${BACKUP_FILE}"   # Bắt buộc trả về 0

# 3. Xác minh checksum
shasum -a 256 -c "${BACKUP_FILE}.sha256"
```

### Bước 4 — Restore vào Database cô lập (`mbrisk_restore_drill`)
```bash
# Xác nhận chỉ thao tác trên mbrisk_restore_drill (KHÔNG BAO GIỜ chạm mbriskdata)
docker exec mbrisk-db mariadb -u root -p -e "
DROP DATABASE IF EXISTS mbrisk_restore_drill;
CREATE DATABASE mbrisk_restore_drill CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT SELECT, SHOW VIEW ON mbrisk_restore_drill.* TO 'mbriskuser'@'%';
FLUSH PRIVILEGES;
"

time docker exec -i mbrisk-db mariadb -u root -p mbrisk_restore_drill < "${BACKUP_FILE}"
```

### Bước 5 — Tiêu chí kiểm tra sau Restore & Thu thập Evidence
1. **Import clean:** Exit code = `0`, stderr = `0 bytes` (tham chiếu G1: ~`43s`).
2. **Chạy script kiểm chứng chuẩn của repo (`g1_validate_restore.php`):**
   - `DB_DATABASE=mbrisk_restore_drill` (script có guard cứng `exit(2)` nếu chạy nhầm DB khác).
   - Xác nhận khớp 100% số lượng bảng (`329` base tables sau M142), `7` views, `8` triggers, `90` FKs, và row counts của 22 bảng cốt lõi.
3. **So sánh `CHECKSUM TABLE` nguồn vs đích:** Chạy `CHECKSUM TABLE` trên toàn bộ bảng của `mbriskdata` và `mbrisk_restore_drill`, xác nhận khớp 100% (trừ các bảng biến động live như `sessions`, `settings.cron_last_run`) và **xác nhận `mbriskdata` trước/sau drill có checksum không đổi** (`0` ghi vào DB sống).
4. **HTTP Smoke Test trên `mbrisk_restore_drill`:** Khởi chạy PHP built-in server tạm trong `mbrisk-web` trỏ `DB_DATABASE=mbrisk_restore_drill`, kiểm tra HTTP `200` và `0` PHP errors trên 7 trang lõi (`/reports/index.php`, `/management/index.php`, `/admin/delete_risks.php`, `/management/view.php`, `/admin/audit_trail.php`, `/admin/deletion_jobs.php`, `/admin/user_scope_management.php`).
5. **Bằng chứng bắt buộc lưu lại cho Gate B:** File `.sha256`, log `grep` = `0`, log import, output `g1_validate_restore.php`, bảng đối chiếu `CHECKSUM TABLE` trước/sau, và chữ ký xác nhận của DBA + Data Owner.
