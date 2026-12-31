#!/usr/bin/env bash
# Build the exact Luna Frontier stable asset set locally or in the release workflow.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(awk '/^Version:/ { print $2; exit }' style.css)
library_version=$(awk '/^ \* Version:/ { print $3; exit }' plugins-embedded/node-library/node-library.php)
interactive_version=$(awk '/^ \* Version:/ { print $3; exit }' plugins-embedded/luna-interactive/luna-interactive.php)
for stable_version in "$version" "$library_version" "$interactive_version"; do
  if [[ ! "$stable_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Invalid stable version: $stable_version" >&2
    exit 1
  fi
done

stamp=$(date -u +%Y%m%dT%H%M%SZ)
built_at=$(date -j -u -f '%Y%m%dT%H%M%SZ' "$stamp" '+%FT%TZ' 2>/dev/null ||
  date -u -d "${stamp:0:8} ${stamp:9:2}:${stamp:11:2}:${stamp:13:2} UTC" '+%FT%TZ')
source_sha=$(git rev-parse HEAD)
build_id="$stamp-$(git rev-parse --short HEAD)"
tag="luna-frontier-v$version-$build_id"

jq -n --arg id "$build_id" --arg time "$built_at" --arg version "$version" \
  '{build_id: $id, built_at: $time, version: $version}' > build.json
bash scripts/build-luna-zip.sh
bash scripts/build-plugin-zips.sh
plugins=$(
  while IFS= read -r slug; do
    plugin_version=$(awk '/^ \* Version:/ { print $3; exit }' "plugins-embedded/$slug/$slug.php")
    [[ "$plugin_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || exit 1
    plugin_sha=$(shasum -a 256 "production_plugins/$slug.zip" | awk '{print $1}')
    printf '%s\t%s\t%s\n' "$slug" "$plugin_version" "$plugin_sha"
  done < <(bash scripts/build-plugin-zips.sh --list) |
    jq -Rn '[inputs | split("\t") | {(.[0]+"/"+.[0]+".php"): {asset: (.[0]+".zip"), version: .[1], sha256: .[2]}}] | add'
)

sha256=$(shasum -a 256 luna.zip | awk '{print $1}')
library_sha256=$(shasum -a 256 production_plugins/node-library.zip | awk '{print $1}')
interactive_sha256=$(shasum -a 256 production_plugins/luna-interactive.zip | awk '{print $1}')
jq -n --arg tag "$tag" --arg version "$version" --arg build_id "$build_id" --arg sha256 "$sha256" \
  --arg library_version "$library_version" --arg library_sha256 "$library_sha256" \
  --arg interactive_version "$interactive_version" --arg interactive_sha256 "$interactive_sha256" \
  --arg source_sha "$source_sha" --argjson plugins "$plugins" \
  '{tag: $tag, version: $version, build_id: $build_id, asset: "luna.zip", sha256: $sha256,
    plugin_version: $library_version, plugin_sha256: $library_sha256,
    interactive_asset: "luna-interactive.zip", interactive_version: $interactive_version,
    interactive_sha256: $interactive_sha256, source_sha: $source_sha, plugins: $plugins}' > luna-release.json
{
  shasum -a 256 luna.zip luna-release.json
  while IFS= read -r slug; do
    (cd production_plugins && shasum -a 256 "$slug.zip")
  done < <(bash scripts/build-plugin-zips.sh --list)
} > SHA256SUMS

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
  echo "tag=$tag" >> "$GITHUB_OUTPUT"
fi
