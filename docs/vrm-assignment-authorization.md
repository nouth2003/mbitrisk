# VRM Assignment-Based Authorization

## 1. Mô hình mới (sau refactor)

Authorization của VRM Assessment được xác định bởi **workflow assignment**
(`vrm_assessment_assignments`) — assignment là một **nguồn ủy quyền chính thức**
(official authorization source), KHÔNG phải quyền hạn phụ trợ.

Một assignment chỉ có hiệu lực khi hàng (row) đang ở trạng thái **hoạt động**:

| Status hàng assignment | Cấp quyền |
|---|---|
| `ASSIGNED`, `ACCEPTED`, `IN_PROGRESS` | **Có** (active) |
| `COMPLETED`, `RETURNED` | **Không** (không tự cấp gì) |

> "Latest assignment ≠ active authorization". Một assignment `COMPLETED`/`RETURNED`
> không tự thân cấp quyền; quyền truy cập còn lại phải đến từ owner / RBAC /
> approval chain.

### 1.1 Phân quyền theo vai trò assignment

| Vai trò | VIEW | EDIT risk/questionnaire | Workflow action |
|---|---|---|---|
| **REVIEWER** (active) | ✅ | ✅ (trong các pha review đang mở) | Start Review, Submit Review, Return (khởi động lại), `review_approval` ❌ |
| **TEAM_LEADER** (active) | ✅ | ❌ (TL thao tác workflow, không sửa field rủi ro) | Assign/Reassign Reviewer, Final Approve/Return (`review_approval`), Reopen (chỉ TL-of-record) |
| **Owner** (`requested_by`) | ✅ (quyền owner được giữ) | ✅ ở `Draft`; khi review đang mở thì edit thuộc reviewer | Submit (Draft), Send to Team Leader |
| **Admin** (RBAC) | ✅ (RBAC giữ nguyên) | ✅ (RBAC giữ nguyên) | Assignment workflow KHÔNG có bypass: assign reviewer ❌, `review_approval` ❌ |
| **Approval chain** | ✅ (nếu trong chuỗi phê duyệt) | – | Approve chỉ qua step đang pending + `vrm_user_can_approve_step` |

### 1.2 Quy tắc cốt lõi

1. **Assigned → có quyền đúng theo vai trò được giao** (view/edit/workflow tương ứng).
2. **Reviewer** được assign nhưng không phải Owner → **được VIEW và EDIT** các phần
   risk item / questionnaire / nội dung review trong các pha review đang mở.
3. **Team Leader** được assign → **được VIEW và thao tác workflow TL**
   (assign/reassign reviewer, final approve/return); không tự thân được edit field rủi ro.
4. **Assignment = nguồn ủy quyền chính thức**: người chỉ có assignment vẫn được
   quyền; người không có assignment cũng không bị thiếu quyền nếu có owner/RBAC khác.
5. **Không phá vỡ RBAC/admin/approval**: admin vẫn xem/edit/duyệt qua RBAC; chuỗi
   phê duyệt giữ nguyên.
6. **Không gỡ quyền Owner**: owner vẫn view/create/edit(Draft)/submit/send-TL.
7. **Assignment ≠ full power**: assignment KHÔNG cấp assign-reviewer (chỉ TL),
   KHÔNG cấp final approval (chỉ qua approval chain/`review_approval` của TL),
   KHÔNG cấp reopen (chỉ TL-of-record).
8. **Không bypass cho assignment**: admin/owner/TL assignment không cho reviewer;
   admin không được assign-reviewer qua bypass; mọi quyền workflow đều qua assignment.
9. Enforcement ở **cả UI và API/server-side** (xem mục 5).

## 2. So sánh trước/sau

| Khía cạnh | Trước | Sau |
|---|---|---|
| Nguồn quyền xem | owner + team + center + approval history | + **active assignment** (REVIEWER/TL) |
| EDIT reviewer khi `REVIEW_IN_PROGRESS` | ❌ (bug) | ✅ qua active REVIEWER assignment |
| List visibility SQL | chỉ `requested_by = uid` (reviewer bị mất khỏi list) | + 1 EXISTS subquery active assignment |
| Helpers | rải rác, lặp `vrm_rbac_user_has_active_assignment` | tập trung `vrm_user_is_assigned` / `vrm_user_can_*_by_assignment` (SSOT) |
| API gate assign-reviewer | (giữ) | chỉ active TEAM_LEADER, admin không bypass |

## 3. Các helper trung tâm (`vrm/includes/vrm_rbac.php`)

```php
vrm_assignment_workflow_roles(): array                       // ['TEAM_LEADER','REVIEWER']
vrm_user_is_assigned(int $user_id, int $assessment_id, string $role): bool   // SSOT, wrapper vrm_rbac_user_has_active_assignment
vrm_user_has_any_active_assignment(int $user_id, int $assessment_id): bool
vrm_user_can_view_assessment_by_assignment(int $user_id, $assessment, ?string $role = null): bool
vrm_user_can_edit_assessment_by_assignment(int $user_id, $assessment, string $role = 'REVIEWER'): bool
vrm_user_can_edit_risk_items_by_assignment(int $user_id, $assessment): bool  // alias
```

Mọi nơi cần kiểm tra assignment đều dùng các helper này (không duplicate SQL).

## 4. Lifecycle & trạng thái

- Pha review mở: `Assigned`, `Under_Review`, `IN_REVIEW`, `ASSIGNED_TO_TEAM_LEADER`,
  `REVIEW_IN_PROGRESS`.
- `rbac_can_edit_vrm_assessment` cho phép reviewer edit khi status nằm trong pha
  review mở **và** user có active REVIEWER assignment (hoặc `rbac_can_review_vrm_assessment`).
- Transition service (`VrmWorkflowService`) vẫn là máy trạng thái; các cổng authorization
  của endpoint gọi `rbac_can_*` trước khi `transition()`.

## 5. Enforcement

### UI (`vrm/risk_assessment.php`)
Mọi nút điều khiển đi qua flag tập trung:
- `$vrm_can_edit_assessment = rbac_can_edit_vrm_assessment(...)` → edit UI risk items.
- `$vrm_can_assign_reviewer = rbac_can_assign_vrm_reviewer(...)`.
- `$vrm_can_start_review / $vrm_can_complete_review / $vrm_can_final_approve / $vrm_can_return_review / $vrm_can_reopen`
  đều wrap `rbac_can_*`. Không có JS authz độc lập.

### API (`api/vrm/*.php`, `vrm/api/*.php`)
- Bootstrap yêu cầu xem trước: `vrm_assignment_api_require_assessment` =
  `rbac_can_view_vrm_assessment || rbac_can_admin_vrm` (fail closed).
- Endpoint cụ thể kiểm tra gate mạnh hơn sau đó, ví dụ:
  - `start_review.php`: `rbac_can_review_vrm_assessment` **và** `vrm_actor_is_active_reviewer` → 403.
  - `assign_reviewer.php`: service `ACTION_ASSIGN_REVIEWER` → `rbac_can_assign_vrm_reviewer`
    (chỉ active TL, không bypass) → 403.
  - `submit_review.php`: `ACTION_SUBMIT_REVIEW` → `rbac_can_review` + active reviewer → 403.
  - `return_review.php`: từ `PENDING_TEAM_LEADER_APPROVAL` → `rbac_can_vrm_review_approval` → 403.
  - `reopen_assessment.php`: `ACTION_REOPEN` → `rbac_can_reopen_vrm_assessment`
    (TL-of-record) → 403.
- Denial đều log qua `vrm_rbac_log_assignment_denial` / `vrm_log_unauthorized_access` /
  `vrm_audit_security_denied`.

### List / báo cáo
`vrm_sql_assessment_visibility` thêm 1 EXISTS subquery cho active assignment
(REVIEWER/TL), không N+1.

## 6. Test

```
docker exec mbrisk-web php /var/www/simplerisk/tests/vrm_assignment_authorization_test.php
```

133 assertions: ma trận role/status, reassignment, COMPLETED/RETURNED không cấp quyền,
không bypass admin, visibility SQL end-to-end, transition service 403, và API endpoint
HTTP code thật (start/assign/submit/return/reopen).

## 7. Ghi chú bảo mật

- `COMPLETED`/`RETURNED` assignment không tự cấp quyền xem trong list SQL.
- Reopen yêu cầu TL-of-record nhưng vẫn phải qua cổng view của API
  (`require_assessment`); TL-of-record chỉ dùng assignment `COMPLETED` (không active)
  nên cần có thêm owner/RBAC/team để truy cập.
- Admin vẫn duyệt qua approval RBAC (giữ nguyên), nhưng KHÔNG được quyền
  assign-reviewer / `review_approval` (không bypass).
