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
# php-nextgen emits spec defaults as single-quoted PHP strings without escaping; an apostrophe in a default
# (e.g. "broker's position") is a parse error. Escape inner apostrophes on `setIfExists(..., '<default>')` lines.
python3 - <<'PY'
import pathlib, re
pat = re.compile(r"^(\s*\$this->setIfExists\('[^']*', \$data \?\? \[\], ')(.*)('\);\s*)$")
for path in pathlib.Path("src/Model").glob("*.php"):
    out, changed = [], False
    for line in path.read_text().split("\n"):
        m = pat.match(line)
        if m and re.search(r"(?<!\\)'", m.group(2)):
            line = m.group(1) + re.sub(r"(?<!\\)'", r"\\'", m.group(2)) + m.group(3)
            changed = True
        out.append(line)
    if changed:
        path.write_text("\n".join(out))
PY
