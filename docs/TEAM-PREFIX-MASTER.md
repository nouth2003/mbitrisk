# TEAM PREFIX MASTER REGISTER (APPROVED & BACKFILLED)

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Approval & Backfill Date:** 2026-12-25  
**Migration:** `code-mbrisk/database/migrations/151_backfill_57_team_prefixes.sql`  
**Database Source:** `mbriskdata.team` (**57 / 57 populated, 100% unique, immutable**)

---

## Verification Summary (`VERIFIED`)

| Metric | Count | Status |
|---|---:|---|
| Total Teams in `mbriskdata.team` | **57** | 100% populated (`0 NULL`) |
| Unique Prefixes (`uk_team_prefix`) | **57 / 57** | 0 duplicates, 0 format violations (`^[A-Z0-9]{1,10}$`) |
| Permanent Registry (`team_prefix_registry`) | **57** | Permanently locked against reuse |
| Audit Events (`team_audit_log`) | **57** | Correlated `operation_id` recorded |
| Standardized Overrides Approved by Owner | **5** | `#2 ITRISK`, `#10 INTTEST`, `#16 PMO`, `#18 INTSOL`, `#36 IMPCTRL` |
| Additional DB Teams Approved by Owner | **2** | `#51 CNTTRISK`, `#65 PAYMENT` |

---

## Final Approved 57-Team Prefix Table

| Team ID (`team.value`) | Team Name (Database) | Center ID | Center / BLOCK Name | Approved Prefix | Status |
|---:|---|---:|---|---|---|
| 1 | Phòng Quản trị và CNTT tập đoàn | 1 | Trung tâm Quản trị CNTT - Khối CNTT | `GROUPIT` | APPROVED & LOCKED |
| 2 | Phòng Quản lý RR&TT | 1 | Trung tâm Quản trị CNTT - Khối CNTT | `ITRISK` | APPROVED & LOCKED *(standardized from `RISK`)* |
| 3 | Phòng Quản lý đầu tư và đối tác | 1 | Trung tâm Quản trị CNTT - Khối CNTT | `INVEST` | APPROVED & LOCKED |
| 4 | Phòng BA Khách hàng số | 8 | Trung tâm BA - Khối CNTT | `BACUST` | APPROVED & LOCKED |
| 5 | Phòng BA dịch vụ số | 8 | Trung tâm BA - Khối CNTT | `BADIG` | APPROVED & LOCKED |
| 6 | Phòng BA tín dụng và quản trị rủi ro | 8 | Trung tâm BA - Khối CNTT | `BACR` | APPROVED & LOCKED |
| 7 | Phòng BA tài trợ TM&SQ | 8 | Trung tâm BA - Khối CNTT | `BATFS` | APPROVED & LOCKED |
| 8 | Phòng Kiểm thử UD số | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `DIGTEST` | APPROVED & LOCKED |
| 9 | Phòng Kiểm thử nghiệp vụ lõi | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `CORETEST` | APPROVED & LOCKED |
| 10 | Phòng Kiểm thử UD nội bộ | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `INTTEST` | APPROVED & LOCKED *(standardized from `INBTEST`)* |
| 11 | Phòng BA hỗ trợ KD | 8 | Trung tâm BA - Khối CNTT | `BABIZ` | APPROVED & LOCKED |
| 12 | Phòng ĐBCL DV CNTT | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `ITQAS` | APPROVED & LOCKED |
| 13 | Phòng BA Quản trị DN | 8 | Trung tâm BA - Khối CNTT | `BACORP` | APPROVED & LOCKED |
| 14 | Phòng BA nguồn vốn & UDQL | 8 | Trung tâm BA - Khối CNTT | `BATREAS` | APPROVED & LOCKED |
| 15 | Phòng Nền tảng kiểm thử | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `TESTPLAT` | APPROVED & LOCKED |
| 16 | Phòng QLDA và TKTN | 10 | Trung tâm Đảm bảo chất lượng - Khối CNTT | `PMO` | APPROVED & LOCKED *(standardized from `PMOTKTN`)* |
| 17 | Phòng Ngân hàng lõi | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT | `COREBANK` | APPROVED & LOCKED |
| 18 | Phòng Giải pháp QTNB | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT | `INTSOL` | APPROVED & LOCKED *(standardized from `BIZSOL`)* |
| 19 | Phòng Công nghệ tự động hoá | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT | `AUTOTECH` | APPROVED & LOCKED |
| 20 | Phòng Tích hợp | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT | `INTEG` | APPROVED & LOCKED |
| 21 | Phòng Kiến trúc ứng dụng | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT | `APPARC` | APPROVED & LOCKED |
| 22 | Phòng Công nghệ dịch vụ số | 4 | Trung tâm Công nghệ số - Khối CNTT | `DIGTECH` | APPROVED & LOCKED |
| 23 | Phòng Công nghệ KHCN | 4 | Trung tâm Công nghệ số - Khối CNTT | `RETAILTECH` | APPROVED & LOCKED |
| 24 | Phòng Công nghệ quy trình tự động | 4 | Trung tâm Công nghệ số - Khối CNTT | `BPMAUTO` | APPROVED & LOCKED |
| 25 | Phòng Công nghệ quản lý khách hàng | 4 | Trung tâm Công nghệ số - Khối CNTT | `CUSTTECH` | APPROVED & LOCKED |
| 26 | Phòng Công nghệ trợ lý ảo | 7 | Trung tâm AI - Khối CNTT | `VATECH` | APPROVED & LOCKED |
| 27 | Phòng Công nghệ thị giác máy tính | 7 | Trung tâm AI - Khối CNTT | `CVTECH` | APPROVED & LOCKED |
| 28 | Phòng Công nghệ Ngôn ngữ và TN | 7 | Trung tâm AI - Khối CNTT | `LANGTECH` | APPROVED & LOCKED |
| 29 | Phòng Nghiên cứu PT & UD AI | 7 | Trung tâm AI - Khối CNTT | `AIRND` | APPROVED & LOCKED |
| 30 | Phòng Hỗ trợ DVCNTT | 3 | Trung tâm VHDVCN - Khối CNTT | `ITSUPPORT` | APPROVED & LOCKED |
| 31 | Phòng CNTT miền Trung | 3 | Trung tâm VHDVCN - Khối CNTT | `ITCENT` | APPROVED & LOCKED |
| 32 | Phòng CNTT miền Nam | 3 | Trung tâm VHDVCN - Khối CNTT | `ITSOUTH` | APPROVED & LOCKED |
| 33 | Phòng Vận hành HT CNTT | 3 | Trung tâm VHDVCN - Khối CNTT | `ITOPS` | APPROVED & LOCKED |
| 34 | Phòng Quản trị ứng dụng | 3 | Trung tâm VHDVCN - Khối CNTT | `APP` | APPROVED & LOCKED |
| 35 | Phòng Quản trị CSDL | 3 | Trung tâm VHDVCN - Khối CNTT | `DBA` | APPROVED & LOCKED |
| 36 | Phòng Kiểm soát tác động & GPNT | 3 | Trung tâm VHDVCN - Khối CNTT | `IMPCTRL` | APPROVED & LOCKED *(standardized from `IMPSOL`)* |
| 37 | Phòng Mạng & TBĐC | 9 | Trung tâm Hạ tầng - Khối CNTT | `NETWORK` | APPROVED & LOCKED |
| 38 | Phòng Hạ tầng máy chủ | 9 | Trung tâm Hạ tầng - Khối CNTT | `SERVER` | APPROVED & LOCKED |
| 39 | Phòng Hạ tầng TTDL | 9 | Trung tâm Hạ tầng - Khối CNTT | `DCINFRA` | APPROVED & LOCKED |
| 40 | Phòng Điện toán đám mây | 9 | Trung tâm Hạ tầng - Khối CNTT | `CLOUD` | APPROVED & LOCKED |
| 41 | Phòng Giám sát & Điều tra ANM | 2 | Trung tâm An toàn thông tin - Khối CNTT | `SOC` | APPROVED & LOCKED |
| 42 | Phòng Vận hành ATTT | 2 | Trung tâm An toàn thông tin - Khối CNTT | `SECOPS` | APPROVED & LOCKED |
| 43 | Phòng Đảm bảo ATTT | 2 | Trung tâm An toàn thông tin - Khối CNTT | `SECGOV` | APPROVED & LOCKED |
| 51 | Rủi ro Khối CNTT | 12 | Khối CNTT [BLOCK] | `CNTTRISK` | APPROVED & LOCKED *(Owner-approved addition)* |
| 53 | Phòng Kiến trúc dữ liệu | 11 | Khối Dữ liệu [BLOCK] | `DATAARC` | APPROVED & LOCKED |
| 54 | Phòng Chính sách & Chất lượng dữ liệu | 22 | Trung tâm Quản trị dữ liệu - Khối Dữ liệu | `DATAGOV` | APPROVED & LOCKED |
| 55 | Phòng Quản lý cấu trúc dữ liệu | 22 | Trung tâm Quản trị dữ liệu - Khối Dữ liệu | `DATASTR` | APPROVED & LOCKED |
| 56 | Phòng Phân tích khách hàng cá nhân | 21 | Trung tâm Phân tích kinh doanh - Khối Dữ liệu | `RETAILAN` | APPROVED & LOCKED |
| 57 | Phòng Phân tích khách hàng Doanh nghiệp | 21 | Trung tâm Phân tích kinh doanh - Khối Dữ liệu | `CORPAN` | APPROVED & LOCKED |
| 58 | Phòng Phân tích quản trị | 21 | Trung tâm Phân tích kinh doanh - Khối Dữ liệu | `MGMTAN` | APPROVED & LOCKED |
| 59 | Phòng Mô hình kinh doanh | 20 | Trung tâm Mô hình kinh doanh - Khối Dữ liệu | `BIZMODEL` | APPROVED & LOCKED |
| 60 | Phòng Công nghệ mô hình | 20 | Trung tâm Mô hình kinh doanh - Khối Dữ liệu | `MODELTECH` | APPROVED & LOCKED |
| 61 | Phòng Tích hợp và Phát triển dữ liệu Big data | 19 | Trung tâm Công nghệ dữ liệu - Khối Dữ liệu | `BIGDATA` | APPROVED & LOCKED |
| 62 | Phòng Kiểm thử Dữ liệu | 19 | Trung tâm Công nghệ dữ liệu - Khối Dữ liệu | `DATATEST` | APPROVED & LOCKED |
| 63 | Phòng Tích hợp và phát triển dữ liệu kinh doanh | 19 | Trung tâm Công nghệ dữ liệu - Khối Dữ liệu | `BIZDATA` | APPROVED & LOCKED |
| 64 | Phòng Tích hợp và phát triển dữ liệu nền tảng | 19 | Trung tâm Công nghệ dữ liệu - Khối Dữ liệu | `PLATDATA` | APPROVED & LOCKED |
| 65 | Phòng Thanh toán | 23 | Trung tâm Thanh toán và tài trợ thương mại - Khối Vận hành | `PAYMENT` | APPROVED & LOCKED *(Owner-approved addition)* |
