# User Management — Quản lý người dùng

**Trang:** `admin/user_management.php` (menu **Configure → User Management**)
**Cập nhật:** 2026-12
**Phạm vi:** Tab **Add Users**, tab **Manage Users**, và mối liên hệ với RBAC (quyền/menu).

Tài liệu này mô tả giao diện và hành vi hiện tại của trang quản lý người dùng, bao gồm các thay đổi gần đây:

1. Tab **Manage Users** hiển thị bảng danh sách user với các nút thao tác.
2. Tab **Manage Users** có ô tìm kiếm theo username và sắp xếp theo username.
3. Tab **Add Users** tự động check **User Responsibilities** khi chọn **Role**.

---

## 1. Tab Add Users

Form thêm user mới: `admin/user_management.php` → form `name="add_user"`.

### 1.1. Role → User Responsibilities (tự động check quyền)

Khi chọn một **Role** có sẵn trong dropdown, phần **User Responsibilities** (các checkbox quyền) sẽ tự động được check theo đúng bộ quyền của role đó.

**Luồng hoạt động:**

```
Chọn Role (select#user_business_roles)
   → sự kiện change
   → get_responsibilities(role_id)
   → GET /api/role_responsibilities/get_responsibilities?role_id=<id>
   → API get_role(role_id) trả về { value, admin, default, responsibilities: [permission_id,...] }
   → update_widget(responsibilities)   // js/simplerisk/permissions-widget.js
   → check các checkbox quyền tương ứng + set trạng thái Admin
```

- Dropdown Role được tạo bởi `create_dropdown("user_business_roles", $default_role_id)` nên select có
  `id="user_business_roles"` và `name="user_business_roles"`.
- Nếu có role mặc định (`get_default_role_id()`), trang tự gọi `get_responsibilities(<default_role_id>)`
  khi `document ready` để check sẵn quyền của role mặc định.
- Nếu bỏ chọn role (giá trị rỗng), toàn bộ checkbox quyền được bỏ check và widget trở về trạng thái editable.

> **Lỗi đã sửa:** trước đây handler JS gắn vào `$("#role")` — trong khi select thực tế có
> `id="user_business_roles"` — nên sự kiện `change` không bao giờ chạy và quyền không được check.
> Đã đổi sang `$("#user_business_roles").change(...)`.

**Ghi chú kỹ thuật:**

- API: `includes/api.php` → `getResponsibilitiesByRoleIdForm()`; route
  `/api/role_responsibilities/get_responsibilities` (`api/index.php`, `api/v2/index.php`).
- Dữ liệu quyền của role lấy từ `get_role()` → `get_responsibilites_by_role_id()`, ưu tiên bảng RBAC
  hợp nhất (`role_permissions` qua `rbac_store_get_permission_ids_for_legacy_role()`), fallback
  `_archive_role_responsibilities` / `role_responsibilities`.
- Widget checkbox: `js/simplerisk/permissions-widget.js` (`update_widget`, `sync_permission_checkboxes`,
  `isFlagOn`, `permissions_widget_set_all_checked`).

### 1.2. Lưu user mới

- POST field chính: `add_user`, `type`, `name`, `email`, `new_user` (username), `password`,
  `repeat_password`, `team[]`, `user_business_roles` (role), `admin`, `multi_factor`,
  `change_password`, `permissions[]`.
- `$role_id = (int) ($_POST['user_business_roles'] ?? $_POST['role'] ?? 0)` (hỗ trợ cả 2 tên field).
- Hàm xử lý: `add_user(...)`; sau đó `rbac_store_provision_user_rbac_assignment(...)` để tạo `role_scopes`
  tương ứng với business role.

---

## 2. Tab Manage Users

### 2.1. Bảng danh sách user

Bảng hiển thị toàn bộ user trong hệ thống với các cột:

| Cột | Nguồn dữ liệu | Ghi chú |
|---|---|---|
| **User ID** | `user.value` | |
| **User name** | `user.username` | |
| **Full Name** | `user.name` | |
| **E-mail** | `user.email` | |
| **Action** | — | Các nút thao tác (xem 2.2) |

**Sắp xếp:** danh sách được sắp xếp theo **username** (`ORDER BY username`).

**Tìm kiếm:** ô **Search Username** phía trên bảng lọc client-side theo cột username (không phân biệt
hoa/thường, khớp chuỗi con) ngay khi gõ.

```html
<input id="manage_users_search" type="text" class="form-control" ...>
<table id="manage_users_table" class="table table-striped table-bordered"> ... </table>
```

```js
$("#manage_users_search").on("keyup", function() {
    var query = $(this).val().toLowerCase();
    $("#manage_users_table tbody tr").each(function() {
        var username = $(this).find("td:eq(1)").text().toLowerCase(); // cột User name
        $(this).toggle(username.indexOf(query) !== -1);
    });
});
```

### 2.2. Các nút trong cột Action

Mỗi dòng user có các nút sau (mỗi nút là một `<form method="post">` nhỏ, độc lập):

| Nút | Hành vi | POST field | Handler |
|---|---|---|---|
| **View** | Mở trang cập nhật user `view_user_details.php` | `user=<id>` | `view_user_details.php` |
| **Enable / Disable** | Toggle theo trạng thái hiện tại: user đang bật → hiện **Disable**; đang tắt → hiện **Enable** | Disable: `enabled_users_all=<id>` + `disable_user`; Enable: `disabled_users_all=<id>` + `enable_user` | `disable_user()` / `enable_user()` |
| **Delete** | Xóa user (có hộp thoại xác nhận) | `user=<id>` + `delete_user` | Khối `delete_user` trong `user_management.php` |
| **Password reset** | Gửi email đặt lại mật khẩu | `user=<id>` + `password_reset` | `password_reset_by_userid()` |
| **Reset MFA** | Reset MFA của user | `user=<id>` + `mfa_reset` (+ `mfa_token`) | Khối `mfa_reset` trong `user_management.php` |

**Chi tiết hành vi:**

- **Enable/Disable**: chỉ hiển thị một nút tại một thời điểm dựa trên `user.enabled`.
- **Delete**: có `confirm()` trước khi submit (`form.delete-user-form`).
- **Reset MFA**:
  - Nếu admin đang đăng nhập **có bật MFA**, phía trên bảng hiển thị ô **MFA Token** (`#admin_mfa_token`).
    Khi bấm **Reset MFA**, JS tự copy token vào hidden field `mfa_token` của form tương ứng
    (`form.mfa-reset-form` → `.mfa_token_field`) trước khi submit.
  - Nếu admin không bật MFA, không cần token.
- **Tự bảo vệ admin**: với user là chính admin đang đăng nhập, nút **Disable** và **Delete** bị `disabled`
  kèm tooltip (`AdminCantDisableItself` / `AdminCantDeleteItself`). Server vẫn kiểm tra lại để chặn.

### 2.3. Xử lý phía server (tóm tắt)

Tất cả thao tác đều POST về chính `user_management.php` (trừ **View** post sang `view_user_details.php`):

- `enable_user` → đọc `disabled_users_all`
- `disable_user` → đọc `enabled_users_all` (chặn admin tự disable chính mình)
- `delete_user` → đọc `user` (chặn admin tự xóa chính mình); xóa các bảng phụ thuộc trong transaction
- `password_reset` → đọc `user`; giới hạn 1 yêu cầu / 10 phút
- `mfa_reset` → đọc `user` (+ `mfa_token` nếu admin bật MFA)

---

## 3. Liên hệ với RBAC (quan trọng)

Hệ thống chạy **RBAC hợp nhất strict** (`RBAC_UNIFIED_STRICT=true`). Điều này ảnh hưởng trực tiếp đến
việc menu/quyền có hiển thị hay không:

- Cổng kiểm tra quyền dùng `rbac_can($user_id, $permission)` → đọc từ `role_scopes` → `role_permissions`.
- Bảng legacy `permission_to_user` (do checkbox "User Responsibilities" ghi vào qua `update_permissions()`)
  **bị bỏ qua** khi strict mode bật.
- Vì vậy, để một user thấy/vào được một module (ví dụ **Governance**), role được gán cho user phải có
  permission tương ứng trong `role_permissions`.

### 3.1. Ví dụ: menu Governance không hiển thị

- Menu Governance hiển thị khi `can_show_sidebar_menu('governance', $uid)` = `rbac_can($uid, 'governance')`.
- Trang governance cũng gate bằng `render_header_and_sidebar([...], ['check_governance' => true])`
  → `rbac_page_require_module('governance')`.
- Nếu user được cấp quyền qua checkbox (ghi `permission_to_user`) nhưng role của user thiếu `governance`
  trong `role_permissions` thì menu sẽ **không** hiển thị.

### 3.2. Baseline permission của role

`includes/rbac_unified_store.php` → `rbac_store_role_baseline_permissions_map()` định nghĩa quyền tối thiểu
mà mỗi role phải có. Ví dụ `CENTER_DIRECTOR` gồm:

```
riskmanagement, view_all_risks, governance, manage_review_cycle,
risk_execution, risk_governance, vrm.assessment.view, vrm.assessment.edit
```

Khi lưu role trong Admin UI, `rbac_store_reapply_role_baseline_permissions()` sẽ bổ sung (INSERT IGNORE)
các quyền baseline còn thiếu. Nếu role được tạo trước khi baseline được khai báo, có thể thiếu quyền —
khi đó cần re-apply baseline cho role đó (cùng code path với lưu role).

### 3.3. Khuyến nghị vận hành

- Cấp quyền theo **Role** (business role → `role_permissions`), không chỉ dựa vào checkbox từng user.
- Sau khi đổi quyền role, người dùng có thể cần đăng nhập lại (hoặc refresh) để thấy menu mới.
- Kiểm tra nhanh quyền hiệu lực của user: `rbac_can(<uid>, '<permission>')` và
  `can_show_sidebar_menu('<menu>', <uid>)`.

---

## 4. Các file liên quan

| File | Vai trò |
|---|---|
| `admin/user_management.php` | Trang chính: form Add Users, bảng Manage Users, xử lý POST |
| `admin/view_user_details.php` | Cập nhật user (đích của nút **View**) |
| `includes/api.php` | `getResponsibilitiesByRoleIdForm()` — API lấy quyền theo role |
| `includes/functions.php` | `create_dropdown()`, `get_role()`, `get_responsibilites_by_role_id()`, `add_user()`, `update_user()`, `enable_user()`, `disable_user()` |
| `includes/permissions.php` | `update_permissions()`, `user_has_permission()` (legacy) |
| `includes/rbac_unified.php` | `rbac_can()`, `rbac_unified_permission_set()` |
| `includes/sidebar_visibility.php` | `can_show_sidebar_menu()` |
| `includes/rbac_unified_store.php` | Baseline permission của role, provision `role_scopes` |
| `js/simplerisk/permissions-widget.js` | Widget check quyền (`update_widget`, ...) |
| `languages/en/lang.en.php` | Các key: `UserID`, `Action`, `View`, `SearchUsername`, `AreYouSureYouWantToDeleteThisUser` |

---

## 5. Kiểm thử nhanh (checklist)

**Manage Users**

- [ ] Bảng hiển thị đủ 5 cột: User ID, User name, Full Name, E-mail, Action.
- [ ] Danh sách sắp xếp theo username.
- [ ] Gõ vào ô Search Username → bảng lọc đúng theo username.
- [ ] **View** mở `view_user_details.php` đúng user.
- [ ] **Enable/Disable** đổi trạng thái đúng và nút đổi nhãn tương ứng.
- [ ] **Delete** có xác nhận và xóa đúng user.
- [ ] **Password reset** gửi email (kiểm tra thông báo thành công).
- [ ] **Reset MFA** reset đúng; nếu admin bật MFA thì yêu cầu token hợp lệ.
- [ ] Admin không thể tự Disable/Delete chính mình.

**Add Users**

- [ ] Chọn một Role → phần User Responsibilities tự check đúng quyền của role.
- [ ] Bỏ chọn Role → toàn bộ quyền được bỏ check.
- [ ] Role mặc định được check sẵn khi mở trang.
- [ ] Lưu user mới thành công và user nhận đúng role.
