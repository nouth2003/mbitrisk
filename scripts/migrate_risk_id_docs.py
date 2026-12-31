#!/usr/bin/env python3
"""Phase 2: migrate comments/docblocks from +1000 wording to helper terminology."""

from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

SKIP = {"/vendor/", "/backups/", " copy.php", " copy 2.php", "/node_modules/"}

# (pattern, replacement) — applied to full file text
REPLACEMENTS: list[tuple[str, str]] = [
    # Inline comments
    (r"// Subtract 1000 from the risk_id\b", "// Normalize to internal risk ID via risk_parse_input_id()"),
    (r"// Subtract 1000 from risk_id\b", "// Normalize to internal risk ID via risk_parse_input_id()"),
    (r"// Subtract 1000 from the id\b", "// Normalize to internal risk ID via risk_parse_input_id()"),
    (r"// Subtract 1000 from id\b", "// Normalize to internal risk ID via risk_parse_input_id()"),
    (r"// Convert to display ID \(risk_id \+ 1000\)", "// Convert to display risk ID via risk_get_display_id()"),
    (r"// Convert to display ID by adding 1000", "// Convert to display risk ID via risk_get_display_id()"),
    (r"// Set the display ID \(db_id \+ 1000\) so downstream code works unchanged",
     "// Set display risk ID via risk_get_display_id() so downstream code works unchanged"),
    (r"// Try to use risk_code first, fallback to ID \+ 1000",
     "// Prefer risk_code; fallback to display risk ID via risk_get_display_id()"),
    (r"// Management UI often passes encoded risk ids \(id \+ 1000\); RBAC scope uses DB risks\.id\.",
     "// Management UI often passes display risk IDs; normalize with risk_parse_input_id() for RBAC scope (DB risks.id)."),
    (r"//     \$wheres\[\] = \" a\.id\+1000 = :\{\$bind_param_name\} \";",
     "//     $wheres[] = display-risk-id filter via risk_parse_input_id() (legacy SQL alias removed);"),
    # Docblocks / API
    (r"\* PARAM: id: risk_id \+ 1000", "* PARAM: id: display risk ID (see risk_parse_input_id())"),
    (r"\* POST id: display risk_id \(\+1000\)", "* POST id: display risk ID (external format)"),
    (r"\* GET id: display risk_id \(\+1000\)", "* GET id: display risk ID (external format)"),
    (r"\* Convert management/API risk id \(often id\+1000\) to DB risks\.id\.",
     "* Convert management/API display risk ID to internal risks.id via risk_parse_input_id()."),
    (r"\* Load internal risk row \(id without \+1000 offset\)\.",
     "* Load internal risk row (internal risks.id, not display format)."),
    (r"\* Display risk id \(\+1000 offset\) for dashboard links and forms\.",
     "* Display risk ID (external format) for dashboard links and forms."),
    (r"\* Rewrite legacy display IDs \(internal \+ 1000\) in stored audit messages\.",
     "* Rewrite legacy display risk IDs in stored audit messages (risk_get_display_id())."),
    (r"\* @param int\|string \$display_id  The display ID \(db_id \+ 1000\)",
     "* @param int|string $display_id  Display risk ID (external format)"),
    (r"\* @param int\|string \$risk_id Display id \(>=1000\) or internal id when \$internal_id=true",
     "* @param int|string $risk_id Display risk ID or internal id when $internal_id=true (see risk_parse_input_id())"),
    (r"\* Preload CE rows \+ mitigation ids for internal risk ids \(display id = internal \+ 1000\)\.",
     "* Preload CE rows + mitigation ids for internal risk ids (display via risk_get_display_id())."),
    (r"// If the ID is greater than 1000 or NULL",
     "// If the value looks like a display risk ID (>= CE_RISK_DISPLAY_ID_OFFSET) or NULL"),
    (r"// If the ID is greater than 1000\b",
     "// If the value looks like a display risk ID (>= CE_RISK_DISPLAY_ID_OFFSET)"),
    # SQL script comments
    (r"-- Stage 2: mark pilot risks as v2 \(internal id = display_id - 1000\)",
     "-- Stage 2: mark pilot risks as v2 (internal id via risk_parse_input_id(display_id))"),
    # Test file comments (not assertions)
    (r"— display id \(internal \+ 1000\)", "— display risk ID (risk_get_display_id())"),
    (r"// Explicit regression scenario from production \(internal_id >= 1000 must not subtract 1000\)\.",
     "// Regression: large internal ids must not be treated as display IDs (risk_parse_input_id())."),
    (r"// I — ID > 1000 Regression", "// I — display vs internal ID regression"),
    # Docs markdown
    (r"\*\*\+ 1000\*\*", "**risk_get_display_id()**"),
    (r"`internal \+ 1000`", "`risk_get_display_id(internal)`"),
    (r"\(internal\) \*\*\+ 1000\*\*", "(internal) → display via **risk_get_display_id()**"),
    (r"`>= 1000 \? id - 1000`", "`risk_parse_input_id()`"),
    (r"trừ 1000", "risk_parse_input_id()"),
    (r"`\$_GET\['id'\] = db_id \+ 1000`", "`$_GET['id'] = risk_get_display_id(db_id)`"),
    (r"# Single risk \(internal id or display id ≥ 1000\)",
     "# Single risk (internal id or display risk ID)"),
    (r"nhưng `can_approve\(\)` trừ 1000 lần nữa",
     "nhưng `can_approve()` parse display ID sai (risk_parse_input_id())"),
]


def should_process(path: Path) -> bool:
    s = str(path)
    return not any(x in s for x in SKIP)


def process(path: Path, dry: bool) -> bool:
    if path.suffix not in {".php", ".md", ".sql"}:
        return False
    if not should_process(path):
        return False
    if "refactor_risk_id_helpers" in path.name and path.suffix == ".php":
        return False

    text = path.read_text(encoding="utf-8", errors="replace")
    original = text
    for pat, repl in REPLACEMENTS:
        text = re.sub(pat, repl, text)

    if text == original:
        return False
    if not dry:
        path.write_text(text, encoding="utf-8")
    print(path.relative_to(ROOT))
    return True


def main() -> int:
    dry = "--dry-run" in sys.argv
    n = 0
    for path in sorted(ROOT.rglob("*")):
        if path.is_file() and process(path, dry):
            n += 1
    print(f"Updated {n} files" + (" (dry run)" if dry else ""))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
