#!/bin/bash
# Canonical: .agents/skills; shared skills mirror to .gemini/skills.
# webapp-testing intentionally remains agent-only.
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CANONICAL="$ROOT/.agents/skills"
MIRROR="$ROOT/.gemini/skills"
fail=0
for dir in "$CANONICAL" "$MIRROR"; do
  if [ ! -d "$dir" ]; then
    echo "NG: missing directory: $dir"
    exit 1
  fi
done
for dir in "$CANONICAL"/*/; do
  [ -d "$dir" ] || continue
  name="$(basename "$dir")"
  if [ ! -f "$dir/SKILL.md" ]; then
    echo "NG: missing SKILL.md: $name"
    fail=1
    continue
  fi
  if [ "$name" = "webapp-testing" ] && [ ! -d "$MIRROR/$name" ]; then
    continue
  fi
  if [ ! -d "$MIRROR/$name" ]; then
    echo "NG: missing mirror: $name"
    fail=1
  elif ! diff -qr "$dir" "$MIRROR/$name"; then
    echo "NG: mirror differs: $name"
    fail=1
  fi
done
for dir in "$MIRROR"/*/; do
  [ -d "$dir" ] || continue
  name="$(basename "$dir")"
  if [ ! -d "$CANONICAL/$name" ]; then
    echo "NG: mirror-only skill: $name"
    fail=1
  fi
done
if [ "$fail" -eq 0 ]; then
  echo "OK: shared agent and Gemini skills are synchronized"
fi
exit "$fail"
