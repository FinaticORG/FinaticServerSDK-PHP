#!/usr/bin/env bash
# Print the SDK version (source of truth: src/Version.php).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
sed -n "s/^    public const VERSION = '\(.*\)';$/\1/p" "$ROOT/src/Version.php"
