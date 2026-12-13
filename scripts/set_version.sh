#!/usr/bin/env bash
# Set the SDK version everywhere it appears, then regenerate (needs docker).
# Composer itself takes versions from git tags; composer.json has no version.
# Usage: scripts/set_version.sh 0.2.0
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; cd "$ROOT"
V="${1:?usage: set_version.sh X.Y.Z}"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "not semver: $V" >&2; exit 1; }
sed -i "s/^    public const VERSION = '.*';$/    public const VERSION = '$V';/" src/Version.php
sed -i "s/^  artifactVersion: .*/  artifactVersion: $V/" config/openapi-generator.yaml
scripts/generate.sh >/dev/null
echo "version set to $V"
