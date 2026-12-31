# Sơ đồ kiến trúc hệ thống (Mermaid)

**Nguồn:** [TỔNG QUAN TÍNH NĂNG HỆ THỐNG](./TONG_QUAN_TINH_NANG_HE_THONG.md) · [ISO 27001 Mapping](./ISO27001_MAPPING.md)  
**Mục đích:** Tài liệu kiến trúc / training / chuyển sang draw.io (import Mermaid hoặc vẽ lại theo cấu trúc node)

> **draw.io:** Plugins → Mermaid, hoặc copy từng khối ` ```mermaid ` vào [mermaid.live](https://mermaid.live) rồi export SVG/PNG.

---

## 1. Menu Architecture — Sidebar + RBAC gate

**Luồng:** `sidebar.php` → `can_show_sidebar_menu(key, uid)` trong `includes/sidebar_visibility.php`  
**Nguồn sự thật UI:** `sidebar.php` (không dùng `get_menu_for_user()` / `menu_config.php` để render).

```mermaid
flowchart TB
    subgraph AUTH["Authentication"]
        U[("User session<br/>$_SESSION uid")]
    end

    subgraph RENDER["sidebar.php"]
        SB[Sidebar render loop]
    end

    subgraph GATE["can_show_sidebar_menu()<br/>sidebar_visibility.php"]
        G_GOV[governance]
        G_RM[riskmanagement]
        G_VRM[vrm_module / sub-keys]
        G_RC[review_cycle_management]
        G_MY[my_reporting keys]
        G_ADMIN[reporting_admin]
        G_CFG[configure]
    end

    subgraph CHECKS["Permission checks"]
        P_MOD["rbac_user_has_module_permission()"]
        P_ACC["rbac_user_has_access()"]
        P_SYS["rbac_sidebar_is_system_admin()"]
        P_VRM["vrm_user_can_access_*<br/>vrm_rbac.php"]
    end

    U --> SB
    SB --> G_GOV & G_RM & G_VRM & G_RC & G_MY & G_ADMIN & G_CFG

    G_GOV --> P_MOD
    G_RC --> P_MOD
    G_RM --> P_MOD
    G_MY --> P_ACC
    G_ADMIN --> P_SYS
    G_CFG --> P_SYS
    G_VRM --> P_VRM

    P_MOD --> LEGACY["Fallback:<br/>permission_to_user<br/>legacy user.admin"]
    P_ACC --> RBAC_ASN["get_user_assignments()<br/>or permission access"]
    P_SYS --> GLOBAL["user.admin=1 OR<br/>GLOBAL_ADMIN + GLOBAL scope"]

    subgraph MENUS["Menu sections (if visible)"]
        M1[Governance]
        M2[Risk Management]
        M3[Vendor Risk Management]
        M4[Review Cycle Management]
        M5[My Reporting]
        M6[Reporting Admin]
        M7[Configure]
    end

    G_GOV -->|yes| M1
    G_RM -->|yes| M2
    G_VRM -->|any submenu| M3
    G_RC -->|yes| M4
    G_MY -->|yes| M5
    G_ADMIN -->|yes| M6
    G_CFG -->|yes| M7

    subgraph SUB_GATES["Submenu gates (examples)"]
        S_SUBMIT["risk_submit:<br/>riskmanagement + submit_risks"]
        S_VIEWALL["my_reporting_view_all_risks:<br/>viewrisks OR RISK_MGMT_VIEWER"]
        S_COMP["reporting_admin_compliance:<br/>system admin + compliance"]
        S_VRM_TPL["vrm_templates:<br/>vrm_module + rbac_can_admin_vrm"]
    end

    M2 --> S_SUBMIT
    M5 --> S_VIEWALL
    M6 --> S_COMP
    M3 --> S_VRM_TPL
```

**Ghi chú (từ phân tích):**

| Key | Điều kiện chính |
|-----|-----------------|
| `governance` | Module `governance` |
| `risk_management` | Module `riskmanagement` |
| `risk_submit` | `riskmanagement` + `submit_risks` |
| `review_cycle_management` | Module `governance` |
| `my_reporting` | `rbac_user_has_access()` |
| `reporting_admin` / `configure` | System admin |
| VRM parent | `sidebar_vrm_section_visible()` — OR các submenu |

---

## 2. Risk Lifecycle — Submit → Mitigation → Review → Close

**Trạng thái:** `risks.status` (ví dụ: New, Mitigation Planned, Treated, Closed)  
**Scoring:** `risk_scoring` — inherent / current / residual

```mermaid
stateDiagram-v2
    direction LR

    [*] --> New: Submit risk<br/>management/index.php<br/>API add/saveDetails

    New --> MitigationPlanned: Plan mitigation<br/>my_plan_mitigations.php
    New --> MitigationPlanned: Mitigation planned flag

    MitigationPlanned --> Treated: Accept / implement<br/>acceptMitigation
    MitigationPlanned --> Treated: Status update

    Treated --> Closed: Close risk<br/>API closerisk
    Closed --> Treated: Reopen<br/>API reopen

    note right of New
        Scoring on create
        calculated_risk inherent
        CLASSIC_likelihood x impact
    end note

    note right of MitigationPlanned
        recalculate_current_risk_
        and_residual_risk_new
        Path B: current = inherent x 1-mitigation%
        residual = current x 1-planned%
    end note

    note right of Treated
        Path A classic: current_impact
        likelihood target_* to
        current_risk residual_risk_new
        current_risk_scoring_history
    end note
```

```mermaid
flowchart LR
    subgraph SCORING["risk_scoring (3 tiers)"]
        INH["calculated_risk<br/>INHERENT"]
        CUR["current_risk<br/>CURRENT"]
        RES["residual_risk_new<br/>TARGET / RESIDUAL"]
    end

    subgraph INPUTS["Inputs"]
        L_I["CLASSIC_likelihood<br/>CLASSIC_impact"]
        C_I["current_impact<br/>current_likelihood"]
        T_I["target_impact<br/>target_likelihood"]
        MIT["mitigation_percent<br/>planned_mitigation_percent"]
    end

    L_I --> INH
    C_I --> CUR
    T_I --> RES
    INH --> CUR
    MIT --> CUR
    CUR --> RES
    MIT --> RES

    subgraph FUNC["Functions"]
        CALC["calculate_risk()<br/>max 5x5 = 25 model 3"]
        RECALC["recalculate_current_<br/>risk_and_residual_risk_new()"]
    end

    CALC --> INH
    RECALC --> CUR
    RECALC --> RES
```

**Song song vòng đời — Review (không đổi status chính):**

```mermaid
flowchart TB
    R1[My Review Risks Regularly<br/>my_review_risks.php<br/>next_review_date]
    R2[Perform Management Reviews<br/>my_management_review.php]
    R1 -.->|periodic| REG[(risks register)]
    R2 -.->|management review| REG
```

---

## 3. Review Cycle Workflow — Draft → L1 → L2 → Approved / Rejected

**Bảng:** `risk_review_cycles`, `review_cycle_risks`, `review_cycle_risk_approvals`  
**Hàm:** `get_valid_cycle_transitions()`, `rbac_can_approve_cycle()`

```mermaid
stateDiagram-v2
    direction TB

    [*] --> Draft: create_review_cycle<br/>admin or review_cycle_create

    Draft --> Level1Reviewing: Submit cycle<br/>actual target not Submitted enum

    Level1Reviewing --> WaitingLevel2: All risks L1 Approved<br/>current_approval_level = 2
    Level1Reviewing --> Rejected: L1 Reject

    WaitingLevel2 --> Approved: All risks L2 Approved
    WaitingLevel2 --> Rejected: L2 Reject

    Rejected --> Draft: Re-open cycle

    Approved --> Draft: Admin override only<br/>is_valid_cycle_transition

    note right of Level1Reviewing
        Per-risk approvals
        review_cycle_risk_approvals
        approval_level = 1
        can_approve_level_1
        DEPARTMENT_HEAD + team_id
    end note

    note right of WaitingLevel2
        approval_level = 2
        can_approve_level_2
        CENTER_DIRECTOR + center_id
    end note
```

```mermaid
flowchart LR
    subgraph PER_RISK["Per risk in cycle"]
        RISK[(risk in<br/>review_cycle_risks)]
        A1{L1 Pending/Approved/Rejected}
        A2{L2 Pending/Approved/Rejected}
        RISK --> A1
        A1 -->|Approved all teams| A2
    end

    subgraph UI["Pages"]
        LIST[review_cycles.php]
        DET[review_cycle_detail.php]
        APR[review_cycle_approval.php]
        XLS[download_review_cycle.php<br/>review_cycle_enforce_view_access]
    end

    LIST --> DET --> APR
    DET --> XLS
```

**Trạng thái enum DB (`risk_review_cycles.status`):**  
`Draft` | `Submitted`* | `Level1 Reviewing` | `Waiting Level2` | `Approved` | `Rejected`  
\* `Submitted` giữ backward compat; submit thực tế → `Level1 Reviewing` (code).

---

## 4. RBAC Model — Role, Scope, Enforcement

```mermaid
flowchart TB
    subgraph ROLES["rbac_assignments.role (runtime)"]
        GA[GLOBAL_ADMIN]
        CD[CENTER_DIRECTOR]
        DH[DEPARTMENT_HEAD]
        CO[COORDINATOR]
        RV[RISK_MGMT_VIEWER]
    end

    subgraph SCOPE["scope_type + IDs"]
        GL[GLOBAL<br/>center_id null team_id null]
        CE[CENTER<br/>center_id set]
        TM[TEAM<br/>team_id set]
    end

    GA --> GL
    CD --> CE
    DH --> TM
    CO --> TM
    RV -.->|menu View All<br/>cần xác minh data scope| TM

    subgraph PERM_MAP["get_permissions_of_user_rbac()"]
        GA_P[All possible_permissions]
        CD_P[access riskmanagement<br/>view create update delete risks]
        DH_P[access riskmanagement<br/>view create update risks]
        CO_P[access view create update risks]
    end

    GA --> GA_P
    CD --> CD_P
    DH --> DH_P
    CO --> CO_P
```

```mermaid
flowchart LR
    subgraph ENFORCE["Enforcement layers"]
        UI["UI<br/>can_show_sidebar_menu<br/>render_header check_*"]
        API["API<br/>api_rbac_require<br/>api_rbac_can"]
        SQL["Data<br/>get_risk_scope_filter<br/>user_can_access_risk_in_scope"]
    end

    subgraph SQL_RULES["get_risk_scope_filter()"]
        R1["GLOBAL_ADMIN → 1=1"]
        R2["CENTER_DIRECTOR → risks.center_id IN (...)"]
        R3["DEPT_HEAD / COORDINATOR → risks.team_id IN (...)"]
        R4["RBAC_COMPAT_MODE → OR risks.owner = user_id"]
    end

    UI --> API
    API --> SQL
    SQL --> R1 & R2 & R3 & R4

    subgraph LEGACY["Legacy parallel paths"]
        L1[user.admin column]
        L2[permission_to_user]
        L3[Session flags check_permission]
        L4[menu_config roles ADMIN/RISK_MANAGER<br/>not used for sidebar]
    end

    UI -.-> L1 & L2 & L3
```

```mermaid
flowchart TB
    subgraph APPROVE["Review / VRM approval authority"]
        L1A["Level 1<br/>can_approve_level_1<br/>DEPARTMENT_HEAD + risk.team_id"]
        L2A["Level 2<br/>can_approve_level_2<br/>CENTER_DIRECTOR + risk.center_id"]
        ADM[is_admin / GLOBAL_ADMIN → all"]
    end

    L1A --> RC1[Review Cycle L1]
    L2A --> RC2[Review Cycle L2]
    L1A --> VRM1[VRM assessment L1]
    L2A --> VRM2[VRM assessment L2]
    ADM --> RC1 & RC2 & VRM1 & VRM2
```

**System admin (Configure / Reporting Admin):**  
`rbac_sidebar_is_system_admin` = `user.admin=1` **OR** `GLOBAL_ADMIN` + `GLOBAL`.

---

## 5. VRM Workflow — Vendor → Assessment → Approval → Report

**Bảng:** `vendors`, `vendor_risk_templates`, `vendor_risk_assessments`, `vendor_risk_items`, `risk_template_tables`

```mermaid
flowchart TB
    subgraph SETUP["Setup admin"]
        VT[Vendor Risk Templates<br/>vendor_risk_templates.php]
        TS[Template Sets<br/>risk_template_tables.php<br/>rbac_can_admin_vrm]
        VT --> TS
    end

    V[(vendors)] --> VA[vendor_risk_assessments]

    VA --> DRAFT[status: Draft]
    DRAFT --> SUB[status: Submitted<br/>assessments_api submit]
    SUB --> APR{Approval workflow<br/>approval_workflow.php}
    APR -->|Approved| APP[status: Approved]
    APR -->|Rejected| REJ[status: Rejected<br/>rejection_reason]

    subgraph ITEMS["vendor_risk_items"]
        IT[Items from template or custom<br/>inherent/current/residual ratings<br/>enum impact likelihood]
    end

    VA --> ITEMS

    APP --> REP[Vendor Risk Reports<br/>vendor_risk_report.php]
    APP --> AUD[VRM Audit Log<br/>vrm/audit_log.php]

    subgraph UI_ENTRY["UI entry"]
        VEND[Vendors and Assessments<br/>vrm/vendors.php<br/>vrm_module gate]
    end

    VEND --> V
    VEND --> VA
```

```mermaid
stateDiagram-v2
    direction LR

    [*] --> Draft: create assessment<br/>assessments_api create

    Draft --> Submitted: submit<br/>rbac_can_create/submit rules

    Submitted --> Approved: L1 then L2 approval<br/>approval_api
    Submitted --> Rejected: reject

    Approved --> [*]
    Rejected --> Draft: re-work cần xác minh UI

    note right of Submitted
        Schema also has
        approved_by_risk_coord
        approved_by_team_lead
        VRM RBAC aligns Review Cycle
    end note
```

```mermaid
flowchart LR
    subgraph RBAC_VRM["VRM access gates"]
        M[vrm_module]
        T[vrm_templates + admin vrm]
        A[vrm_approval UI]
        R[vrm_reports]
        L[audit log rbac_can_view_audit_logs]
    end

    M --> VENDERS[vendors.php]
    T --> TPL[templates + template sets]
    A --> APR_UI[approval_workflow.php]
    R --> RPT[vendor_risk_report.php]
    L --> VLOG[audit_log.php]

    subgraph COMPAT["VRM_COMPAT_MODE / session"]
        C1[Session vrm_assessment_* perms]
        C2[Fallback if no rbac_assignments<br/>vrm_precutover_validate.php]
    end

    COMPAT -.-> M
```

---

## Index — File tham chiếu code

| Sơ đồ | File chính |
|-------|------------|
| Menu | `code-mbrisk/sidebar.php`, `includes/sidebar_visibility.php` |
| Risk lifecycle | `management/*.php`, `includes/functions.php`, `includes/api.php` |
| Review cycle | `includes/review_cycles.php`, `governance/review_cycles.php` |
| RBAC | `includes/permissions.php`, `includes/api_rbac.php`, `rbac_assignments` |
| VRM | `vrm/*.php`, `vrm/includes/vrm_rbac.php`, `migrations/create_vrm_tables.sql` |

---

*Tài liệu liên quan: [TONG_QUAN_TINH_NANG_HE_THONG.md](./TONG_QUAN_TINH_NANG_HE_THONG.md) · [ISO27001_MAPPING.md](./ISO27001_MAPPING.md)*
