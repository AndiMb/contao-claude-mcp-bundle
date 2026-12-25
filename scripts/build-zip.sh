#!/usr/bin/env bash
# Baut dist/contao-claude-mcp-bundle-<version>.zip für den Upload im Contao Manager.
# Aufruf: build-zip.sh 0.1.0 [commit]
set -euo pipefail
V="${1:?Version fehlt, z. B. 0.1.0}"; REF="${2:-HEAD}"
cd "$(dirname "$0")/.."; T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
mkdir -p dist; Z="dist/contao-claude-mcp-bundle-$V.zip"; rm -f "$Z"
git show "$REF:composer.json" | sed "s#^    \"type\":#    \"version\": \"$V\",\n    \"type\":#" > "$T/composer.json"
git archive --format=zip --add-file="$T/composer.json" -o "$Z" "$REF" ':(exclude)composer.json'
echo "$Z"
