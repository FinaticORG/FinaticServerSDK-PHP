#!/usr/bin/env bash
# Write the webhook event-type table from the curated spec.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
python3 scripts/gen_webhook_event_types.py
# php-nextgen emits `): ?A|B` for operations with an empty-body response (for
# example 304 Not Modified), which is a syntax error. Rewrite to `A|B|null`.
python3 - <<'PY'
import pathlib, re
for path in pathlib.Path("src/Api").glob("*.php"):
    text = path.read_text()
    fixed = re.sub(r"(\)\s*:\s*)\?([\\\w]+(?:\|[\\\w]+)+)(\s*\n\s*\{)", r"\1\2|null\3", text)
    if fixed != text:
        path.write_text(fixed)
PY
