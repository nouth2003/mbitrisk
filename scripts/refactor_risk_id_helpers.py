#!/usr/bin/env python3
"""Replace raw risk-id ±1000 with risk_id_helper functions."""

from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent

SKIP_FRAGMENTS = (
    "/vendor/",
    "/backups/",
    " copy.php",
    " copy 2.php",
    "/node_modules/",
)

# Files where +1000/-1000 are NOT risk-id related (audit user/framework ids, byte reads).
SKIP_RISK_REFACTOR = {
    "includes/authenticate.php",
    "api/rbac_assignment.php",
    "includes/rbac_api_security.php",
    "includes/governance.php",  # framework_id+1000
    "includes/import/FileParser.php",  # fread 1000 bytes
    "api/audit_logs.php",  # limit max 1000
    "scripts/refactor_risk_id_helpers.php",
    "scripts/refactor_risk_id_helpers.py",
    "includes/risk_id_helper.php",
    "includes/ce_risk_scoring.php",
}

REPLACEMENTS: list[tuple[re.Pattern[str], str]] = [
    # ternary normalize / parse
    (re.compile(r"\$(\w+)\s*>=\s*1000\s*\?\s*\$\1\s*:\s*\$\1\s*\+\s*1000"), r"risk_normalize_to_display_id($\1)"),
    (re.compile(r"\$(\w+)\s*>=\s*1000\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1\b"), r"risk_parse_input_id($\1)"),
    (re.compile(r"\$(\w+)\s*>\s*1000\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1\b"), r"risk_parse_input_id($\1)"),
    (re.compile(r"\(\$(\w+)\s*>=\s*1000\)\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1\b"), r"risk_parse_input_id($\1)"),
    # if display < 1000 += 1000
    (re.compile(r"if\s*\(\s*\$(\w+)\s*<\s*1000\s*\)\s*\{\s*\$\1\s*\+=\s*1000;\s*\}"), r"$\1 = risk_normalize_to_display_id($\1);"),
    # casts and parens subtract
    (re.compile(r"\(\s*int\s*\)\s*\(\s*\$(\w+)\s*-\s*1000\s*\)"), r"risk_parse_input_id($\1)"),
    (re.compile(r"\(\s*\$(\w+)\s*-\s*1000\s*\)"), r"risk_parse_input_id($\1)"),
    (re.compile(r"\(\s*int\s*\)\s*\$(\w+)\s*-\s*1000\b"), r"risk_parse_input_id($\1)"),
    (re.compile(r"\$(\w+)\s*-\s*1000\b"), r"risk_parse_input_id($\1)"),
    # add display
    (re.compile(r"\(\s*int\s*\)\s*\$(\w+)\s*\+\s*1000\b"), r"risk_get_display_id((int) $\1)"),
    (re.compile(r"\$(\w+)\s*\+\s*1000\b"), r"risk_get_display_id((int) $\1)"),
    (re.compile(r"\$risk\['id'\]\s*\+\s*1000"), r"risk_get_display_id((int) $risk['id'])"),
    (re.compile(r"\$row\['id'\]\s*\+\s*1000"), r"risk_get_display_id((int) $row['id'])"),
    (re.compile(r"\$item\['risk_id'\]\s*\+\s*1000"), r"risk_get_display_id((int) $item['risk_id'])"),
    (re.compile(r"\$mitigation\['risk_id'\]\s*\+\s*1000"), r"risk_get_display_id((int) $mitigation['risk_id'])"),
    (re.compile(r"\$array\[0\]\['id'\]\s*\+\s*1000"), r"risk_get_display_id((int) $array[0]['id'])"),
    (re.compile(r"\(\s*int\s*\)\s*\$(\w+)\s*\+\s*1000\s*\)"), r"(risk_get_display_id((int) $\1))"),
    (re.compile(r"\(\s*\$(\w+)\s*\+\s*1000\s*\)"), r"(risk_get_display_id((int) $\1))"),
    (re.compile(r"(\w+)\(\s*\$(\w+)\s*\+\s*1000\s*([,\)])"), r"\1(risk_get_display_id((int) $\2)\3"),
    (re.compile(r"(\w+)\(\s*\(int\)\s*\$(\w+)\s*\+\s*1000\s*([,\)])"), r"\1(risk_get_display_id((int) $\2)\3"),
    (re.compile(r"\[\s*\$(\w+)\s*\+\s*1000\s*\]"), r"[risk_get_display_id((int) $\1)]"),
    (re.compile(r"'\s*\.\s*\(\s*\$(\w+)\s*\+\s*1000\s*\)"), r"' . (risk_get_display_id((int) $\1))"),
    (re.compile(r":\s*\$(\w+)\s*\+\s*1000\b"), r": risk_get_display_id((int) $\1)"),
    (re.compile(r"=\s*\$(\w+)\s*\+\s*1000\b"), r"= risk_get_display_id((int) $\1)"),
    (re.compile(r"\$scores\['display_risk_id'\]\s*=\s*\$display_risk_id\s*>=\s*1000\s*\?\s*\$display_risk_id\s*:\s*\$display_risk_id\s*\+\s*1000"), r"$scores['display_risk_id'] = risk_normalize_to_display_id($display_risk_id)"),
    (re.compile(r"\$_GET\['id'\]\s*=\s*\(int\)\$risk_lookup\['id'\]\s*\+\s*1000"), r"$_GET['id'] = risk_get_display_id((int) $risk_lookup['id'])"),
    (re.compile(r"\(\(int\)\$value\)\s*\+\s*1000"), r"risk_get_display_id((int) $value)"),
    # SQL deprecated marker - leave SQL for manual pass; skip lines with risk_id+1000 in SQL
]

REQUIRE_SNIPPET = "require_once(realpath(__DIR__ . '/risk_id_helper.php'));\n"

RISK_HELPER_CALL = re.compile(r"risk_(get_display_id|parse_input_id|normalize_to_display_id)\(")


def needs_helper(path: Path, content: str) -> bool:
    rel = str(path.relative_to(ROOT)).replace("\\", "/")
    if rel in SKIP_RISK_REFACTOR:
        return False
    if "risk_id_helper.php" in content:
        return False
    if rel == "includes/functions.php":
        return False
    if rel == "includes/ce_risk_scoring.php":
        return False
    return bool(RISK_HELPER_CALL.search(content))


def inject_require(content: str) -> str:
    if "<?php" not in content:
        return content
    if "risk_id_helper.php" in content:
        return content
    # after opening php tag block
    m = re.match(r"(<\?php\s*)(.*)", content, re.DOTALL)
    if not m:
        return content
    head, rest = m.group(1), m.group(2)
    # skip if already requires functions.php (which loads helper)
    if re.search(r"require.*functions\.php", rest[:2000]):
        return content
    return head + "\n" + REQUIRE_SNIPPET + rest


def process_file(path: Path, dry_run: bool) -> bool:
    rel = str(path.relative_to(ROOT)).replace("\\", "/")
    if any(s in str(path) for s in SKIP_FRAGMENTS):
        return False
    if rel in SKIP_RISK_REFACTOR:
        return False

    original = path.read_text(encoding="utf-8", errors="replace")
    if not re.search(r"[\+\-]\s*1000", original):
        return False

    content = original
    for pattern, repl in REPLACEMENTS:
        # skip SQL lines for subtract/add on risk_id+1000
        lines = content.split("\n")
        new_lines = []
        for line in lines:
            # Preserve SQL display-id aliases (converted in a dedicated pass).
            if re.search(r"\+\s*1000", line) and re.search(
                r"\bSELECT\b|\bgroup_concat\b|AS\s+display_risk_id|UPDATE\s+`risks`|risk_id\+1000",
                line,
                re.I,
            ):
                new_lines.append(line)
                continue
            if "write_log(" in line and ("+ 1000" in line or "+1000" in line):
                # user/framework audit offsets — keep
                if "risk_id" not in line and "risk['id']" not in line and "array['risk_id']" not in line:
                    new_lines.append(line)
                    continue
            new_lines.append(pattern.sub(repl, line))
        content = "\n".join(new_lines)

    # fix double-wrap accidents
    content = content.replace("risk_parse_input_id(risk_parse_input_id(", "risk_parse_input_id(")
    content = content.replace("risk_get_display_id((int) risk_get_display_id(", "risk_get_display_id(")
    content = content.replace("risk_normalize_to_display_id(risk_normalize_to_display_id(", "risk_normalize_to_display_id(")

    if content == original:
        return False

    if needs_helper(path, content):
        content = inject_require(content)

    if not dry_run:
        path.write_text(content, encoding="utf-8")
    print(f"{'[dry] ' if dry_run else ''}updated {rel}")
    return True


def main() -> int:
    dry = "--dry-run" in sys.argv
    changed = 0
    for path in sorted(ROOT.rglob("*.php")):
        if process_file(path, dry):
            changed += 1
    print(f"Done: {changed} files")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
