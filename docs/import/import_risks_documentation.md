# Import Risks Documentation

## Overview

The `import_risks.php` file handles the import of risk data from Excel (.xlsx, .xls) or CSV files into the SimpleRisk system. It uses PhpSpreadsheet library to parse Excel files and provides flexible column mapping supporting both Vietnamese and English headers.

## File Location

`/governance/import_risks.php`

## Dependencies

- `renderutils.php` - Header and sidebar rendering
- `permissions.php` - Permission checking
- `governance.php` - Governance functions
- `functions.php` - Core system functions
- `assets.php` - Asset management functions
- PhpSpreadsheet (Composer) - Excel file parsing

## Permission Requirements

- User must have `riskmanagement` permission to access this page

## Main Functionality

### 1. File Upload and Validation

**Supported Formats:**
- .xlsx (Excel 2007+)
- .xls (Excel 97-2003)
- .csv (Comma Separated Values)

**Validation Steps:**
1. Check for upload errors
2. Validate file extension
3. Load file using PhpSpreadsheet
4. Parse worksheet to array

### 2. Header Mapping System

The system uses a flexible header mapping approach that supports:
- Both Vietnamese and English column names
- Flexible column ordering
- Legacy fixed-column templates
- Header-based templates

**Helper Functions:**

- `normalize_header_key($value)` - Normalizes header keys to lowercase, removes colons, trims whitespace
- `build_header_map($header_row)` - Creates a map of normalized header names to column indices
- `get_cell_value($row, $header_map, $possible_headers, $fallback_index)` - Retrieves cell value using header map with fallback to fixed column index

### 3. Column Mapping

The import supports the following columns (with VN/EN alternatives):

| Column Index | Vietnamese Header | English Header | Field Type |
|--------------|-------------------|----------------|------------|
| 0 | - | status | Status |
| - | prefix_code, tiền tố, mã tiền tố | prefix_code, prefix | Prefix Code |
| 1 | tên rủi ro, 1. tên rủi ro | subject | Subject (Required) |
| 2 | mô tả chi tiết về rủi ro, 2. mô tả chi tiết về rủi ro | assessment | Assessment |
| 3 | tài sản bị ảnh hưởng, 3. tài sản bị ảnh hưởng | affected_assets | Affected Assets |
| 4 | đơn vị chức năng, 4. đơn vị chức năng | team | Team |
| 5 | classic: khả năng xảy ra, 5. classic: khả năng xảy ra | classic_likelihood | Classic Likelihood |
| 6 | classic: mức độ tác động, 6. classic mức độ tác động | classic_impact | Classic Impact |
| 7 | - | inherent_risk | Inherent Risk (Derived) |
| 8 | giải pháp hiện tại, 8. giải pháp hiện tại | current_solution | Current Solution |
| 9 | current likelihood, 9. current likelihood | current_likelihood | Current Likelihood |
| 10 | current impact, 10. current impact | current_impact | Current Impact |
| 11 | - | current_risk | Current Risk (Derived) |
| 12 | chiến lược hoạch định, 12. chiến lược hoạch định | planning_strategy | Planning Strategy |
| 13 | yêu cầu an ninh, 13. yêu cầu an ninh | security_requirements | Security Requirements |
| 14 | khuyến nghị về an ninh, 14. khuyến nghị về an ninh | security_recommendations | Security Recommendations |
| 15 | residual likelihood, 15. residual likelihood | target_likelihood | Residual Likelihood |
| 16 | residual impact, 16. residual impact | target_impact | Residual Impact |
| 17 | - | residual_risk_new | Residual Risk (Derived) |
| 18 | chủ sở hữu rủi ro, 18. chủ sở hữu rủi ro | owner | Owner |
| 19 | chịu trách nhiệm giảm thiểu, 20. chịu trách nhiệm giảm thiểu | mitigation_owner | Mitigation Owner |
| 20 | - | - | (Skipped) |
| 21 | nhóm thực hiện, 21. nhóm thực hiện | mitigation_team | Mitigation Team |
| 22 | các bên liên quan khác, 22. các bên liên quan khác | additional_stakeholders | Additional Stakeholders |
| 23 | tính bảo mật, cia: confidentiality, confidentiality impact | confidentiality_impact | Confidentiality Impact (CIA) |
| 24 | tính toàn vẹn, cia: integrity, integrity impact | integrity_impact | Integrity Impact (CIA) |
| 25 | tính sẵn sàng, cia: availability, availability impact | availability_impact | Availability Impact (CIA) |
| - | tham chiếu tới id bên ngoài | reference_id, external_reference_id | Reference ID |
| - | nguyên tắc kiểm soát | control_number | Control Number |
| - | các ghi chép thêm, ghi chép thêm | notes | Notes |
| - | nơi/địa điểm, nơi địa điểm | location | Location |
| - | nguồn gốc rủi ro | source | Source |
| - | nhóm rủi ro | category | Category |
| - | danh mục rủi ro | risk_catalog, risk_catalog_mapping | Risk Catalog |
| - | danh mục mối nguy | threat_catalog, threat_catalog_mapping | Threat Catalog |

### 4. Data Parsing Functions

#### `parseOwner($value, $db)`
Parses owner field - accepts either:
- Numeric user ID
- Username
- User name
- Email address

Returns user ID or 0 if not found.

#### `parseScaleValue($value, $table, $db)`
Parses scale values (likelihood/impact):
- If numeric, returns as integer
- Otherwise, looks up in the specified table (likelihood/impact)
- Returns 0 if not found

#### `parseDropdownValue($value, $table, $db)`
Parses dropdown values:
- If numeric, returns as integer ID
- Otherwise, looks up by name in the specified table
- Returns 0 if not found

#### `parseMultiDropdownValues($value, $table, $db)`
Parses multi-value dropdown fields:
- Splits by `|`, `,`, `;`, or newline
- Returns array of IDs
- Supports both numeric IDs and name lookups

#### `parseMultiOwners($value, $db)`
Parses multiple owner values:
- Splits by `|` or `,`
- Returns array of user IDs
- Supports both numeric IDs and username/name/email lookups

#### `parseCatalogIds($value, $catalog_table, $db)`
Parses catalog IDs (risk_catalog, threat_catalog):
- Splits by `|`, `,`, `;`, or newline
- Supports formats:
  - Numeric ID
  - "NUMBER - NAME" format (extracts number)
  - Name lookup
- Returns array of catalog IDs

#### `parse_cia_impact_value($value)`
Parses CIA (Confidentiality, Integrity, Availability) impact values:
- Accepts numeric values 1-5
- Accepts textual scales:
  - "very low", "v low", "low", "l" → 1 or 2
  - "medium", "med", "m" → 3
  - "high", "h" → 4
  - "very high", "v high", "critical", "severe", "extreme" → 5
- Returns null if invalid

### 5. Import Process Flow

1. **File Upload**
   - Validate file upload
   - Check file extension
   - Load Excel file using PhpSpreadsheet

2. **Header Processing**
   - Extract header row
   - Build header map for flexible column matching

3. **Row Processing**
   - Skip empty rows
   - Extract field values using header map
   - Parse and validate each field

4. **Risk Creation**
   - Call `submit_risk()` to create risk record
   - Auto-derive `center_id` from team
   - Update risk with `center_id`
   - Auto-generate `risk_code` from center prefix

5. **Additional Data**
   - Save CIA impact values
   - Save Classic scoring
   - Import affected assets
   - Update current/target assessments
   - Save mitigation information

6. **Error Handling**
   - Collect errors per row
   - Continue processing remaining rows
   - Display summary at end

### 6. Risk Code Generation

The system auto-generates risk codes using the format: `{center.prefix}-{risk_id}`

**Process:**
1. Get team's `center_id` from team table
2. Get center's `prefix` from centers table
3. Generate risk code: `{prefix}-{risk_id}`
4. Update risk record with generated code

**Note:** The `prefix_code` column in the import file is currently extracted but not used for risk code generation. The system derives the prefix from the team's center instead.

### 7. Legacy Migration Mode

Available only to administrators (admin = 1).

**Features:**
- Allows importing `risk_code` column
- Validates format: `PREFIX-NUMBER`
- Checks prefix existence
- Ensures uniqueness of risk codes

**Usage:**
- Check the "Legacy Migration Mode" checkbox before importing
- Only use when migrating from legacy systems with existing risk codes

### 8. Database Schema Requirements

The import checks for the following CIA impact fields:
- `confidentiality_impact` in `risks` table
- `integrity_impact` in `risks` table
- `availability_impact` in `risks` table

If any of these fields are missing and the import file contains CIA values, the import will fail with an error message to run Database Upgrade.

### 9. Important Notes

**Required Fields:**
- Subject (Tên rủi ro) - Must not be empty

**Default Values:**
- Status: Defaults to "New" if not provided
- Owner: Defaults to importing user if not provided

**Multi-value Fields:**
- Can be separated by `|`, `,`, `;`, or newline
- Examples: "Team A|Team B", "Team A, Team B"

**Dropdown Fields:**
- Can use either ID or Name
- System will lookup by name if not numeric

**Asset Format:**
- Format: `Asset A,Asset B,[Group 1]`
- Supports individual assets and asset groups

**Risk Code:**
- Auto-generated by system
- Do NOT include `risk_code` column in standard import
- Format: `{center.prefix}-{risk_id}`

**Prefix Code:**
- Currently extracted but not used for risk code generation
- System derives prefix from team's center instead
- May be used in future enhancements

### 10. Import Summary

After import completion, the system displays:
- Number of risks imported
- Number of risks skipped
- List of errors (if any)

### 11. Template File

The system provides a downloadable template: `Risks_Import_Template.xlsx`

**Template Structure:**
- 31 columns
- Vietnamese headers
- Sample data for reference
- Includes all supported fields

### 12. Security Considerations

- Permission check: `riskmanagement` required
- Admin-only features: Legacy Migration Mode
- SQL injection prevention: Uses PDO prepared statements
- File upload validation: Extension and error checking

### 13. Error Handling

**Common Errors:**
- Invalid file format
- Missing required fields (subject)
- Database schema missing CIA fields
- Invalid dropdown values
- Invalid user references
- Invalid team references

**Error Display:**
- Errors collected per row
- Processing continues for remaining rows
- Detailed error messages shown in summary

### 14. Performance Considerations

- Processes rows sequentially
- Opens single DB connection for lookups
- `submit_risk()` manages its own DB connections
- Asset import uses separate function
- Large files may require increased PHP execution time limits

### 15. Future Enhancements

**Potential Improvements:**
- Use `prefix_code` column for risk code generation
- Support for bulk operations
- Progress indicator for large imports
- Validation mode (preview before import)
- Support for custom field mappings
- Import history tracking

## Related Files

- `/includes/functions.php` - Core functions including `submit_risk()`, `submit_risk_scoring()`, `submit_mitigation()`
- `/includes/assets.php` - Asset management functions
- `/governance/import_risks.php` - This file
- `Risks_Import_Template.xlsx` - Import template

## Changelog

### Current Version
- Supports flexible header mapping (VN/EN)
- Supports CIA impact fields
- Auto-generates risk codes from center prefix
- Single-team structure (team_id in risks table)
- Legacy migration mode for admin users

### Previous Versions
- Fixed column ordering only
- No CIA impact support
- Manual risk code assignment
- Multi-team structure (risk_to_team junction table)
