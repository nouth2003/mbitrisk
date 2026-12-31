#!/usr/bin/env python3
"""
Independent RFC 8785 (JCS) Canonical JSON + SHA-256 Verifier (Plan 03 Doc 05 §3, OPT-C-02).

Completely independent of PHP CmCanonicalJsonService.
Usage: python3 scripts/cm_option_c_verify.py <json_file_or_dash_for_stdin>
Outputs JSON: {"canonical_sha256": "...", "declared_snapshot_hash": "...", "match": true/false}
"""
import hashlib
import json
import sys
import unicodedata


def jcs_canonicalize(value):
    if value is None:
        return "null"
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, int):
        return str(value)
    if isinstance(value, float):
        if value == 0.0:
            return "0"
        return json.dumps(value)
    if isinstance(value, str):
        nfc = unicodedata.normalize("NFC", value)
        return json.dumps(nfc, ensure_ascii=False, separators=(",", ":"))
    if isinstance(value, list):
        return "[" + ",".join(jcs_canonicalize(item) for item in value) + "]"
    if isinstance(value, dict):
        norm_items = {unicodedata.normalize("NFC", str(k)): v for k, v in value.items()}
        # RFC 8785 §3.2.3: sort by UTF-16BE code units
        sorted_keys = sorted(norm_items.keys(), key=lambda s: s.encode("utf-16-be"))
        parts = [
            json.dumps(k, ensure_ascii=False, separators=(",", ":")) + ":" + jcs_canonicalize(norm_items[k])
            for k in sorted_keys
        ]
        return "{" + ",".join(parts) + "}"
    raise TypeError(f"Unsupported type: {type(value)}")


def main():
    if len(sys.argv) < 2:
        print(json.dumps({"error": "Usage: cm_option_c_verify.py <path|->"}))
        sys.exit(2)
    raw = sys.stdin.read() if sys.argv[1] == "-" else open(sys.argv[1], "r", encoding="utf-8").read()
    data = json.loads(raw)
    declared = None
    to_hash = data
    if isinstance(data, dict) and isinstance(data.get("integrity"), dict) and "snapshot_hash" in data["integrity"]:
        declared = data["integrity"]["snapshot_hash"]
        to_hash = json.loads(json.dumps(data))
        if isinstance(to_hash.get("operation"), dict):
            to_hash["operation"]["status"] = "PREPARING"
        to_hash["integrity"]["snapshot_hash"] = None
    canonical = jcs_canonicalize(to_hash)
    digest = hashlib.sha256(canonical.encode("utf-8")).hexdigest()
    match = (declared is None) or (digest == declared)
    print(json.dumps({
        "canonical_sha256": digest,
        "declared_snapshot_hash": declared,
        "match": match,
    }))
    sys.exit(0 if match else 1)


if __name__ == "__main__":
    main()
