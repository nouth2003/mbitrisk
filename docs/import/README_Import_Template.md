# Risk Import Template - Current Mapping

## File Location
- CSV Template: `/Users/code_prj/mbrisk/Risk_Import_Template_Current_Mapping.csv`

## Field Descriptions

### Risk Information
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| A | subject | ✅ | Risk name/title | "Sample Risk Name" |
| B | status | ❌ | Risk status | "New", "Mitigation", "Closed" |
| C | assessment | ❌ | Risk description | "Detailed risk assessment" |
| D | reference_id | ❌ | External reference ID | "REF-001" |
| E | control_number | ❌ | Control number | "ISO-27001:2022-A.5.1" |
| F | notes | ❌ | Additional notes | "Extra information" |
| G | team | ❌ | Functional unit | "Team A" |
| H | location | ❌ | Site/location | "Location 1" |
| I | source | ❌ | Risk source | "Internal", "External" |
| J | category | ❌ | Risk category | "Financial Risk" |
| K | owner | ❌ | Risk owner | "John Doe" |

### Risk Scoring
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| L | likelihood | ❌ | Classic likelihood (1-5) | 3 |
| M | impact | ❌ | Classic impact (1-5) | 4 |

### Mitigation Information
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| N | current_solution | ❌ | Current solution | "Current solution description" |
| O | current_likelihood | ❌ | Current likelihood (1-5) | 2 |
| P | current_impact | ❌ | Current impact (1-5) | 2 |
| Q | planning_strategy | ❌ | Planning strategy | "Planning strategy" |
| R | security_requirements | ❌ | Security requirements | "Security requirements text" |
| S | security_recommendations | ❌ | Security recommendations | "Security recommendations text" |

### Target Risk Information
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| T | target_likelihood | ❌ | Target likelihood (1-5) | 1 |
| U | target_impact | ❌ | Target impact (1-5) | 1 |

### Mitigation Management
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| V | mitigation_owner | ❌ | Mitigation owner | "Jane Smith" |
| W | mitigation_team | ❌ | Mitigation team | "Team B" |

### Additional Information
| Column | Field | Required | Description | Example Values |
|--------|-------|----------|-------------|---------------|
| X | additional_stakeholders | ❌ | Other stakeholders | "stakeholder1,stakeholder2" |
| Y | confidentiality_impact | ❌ | CIA confidentiality | "High", "Medium", "Low" |
| Z | integrity_impact | ❌ | CIA integrity | "High", "Medium", "Low" |
| AA | availability_impact | ❌ | CIA availability | "High", "Medium", "Low" |
| AB | affected_assets | ❌ | Affected assets | "Asset1,Asset2" |
| AC | risk_catalog | ❌ | Risk catalog | "Catalog1" |
| AD | threat_catalog | ❌ | Threat catalog | "Threat1" |
| AE | regulation | ❌ | Regulation | "Regulation1" |

## Important Notes

### Required Fields
- Only `subject` (Column A) is required for basic risk creation

### Calculated Fields
- `current_risk` = `current_likelihood` × `current_impact`
- `residual_risk_new` = `target_likelihood` × `target_impact`
- `calculated_risk` = `likelihood` × `impact`

### Mitigation Fields Display
The following fields will display in the UI if imported:
- **Mitigation Tab**: current_solution, security_requirements, security_recommendations
- **Target Risk Tab**: security_requirements, security_recommendations

### File Format
- Use CSV format (comma-separated)
- Save with UTF-8 encoding
- Do not include extra columns beyond the defined ones

## Usage Instructions

1. Download the CSV template
2. Fill in your risk data following the field descriptions
3. Save as CSV file
4. Import using the Risk Import interface
5. Review preview before final import

## Troubleshooting

If mitigation fields are not displaying:
1. Check that column headers match exactly (case-sensitive)
2. Ensure data is present in columns N, R, S (current_solution, security_requirements, security_recommendations)
3. Verify import logs for any mapping errors
