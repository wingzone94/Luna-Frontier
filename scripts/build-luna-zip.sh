#!/usr/bin/env bash
#
# Luna Frontier 配布 ZIP（luna.zip）生成スクリプト。
#
# HOW_TO_RELEASE.md 節5 の正本。ローカルのリリース作業と
# .github/workflows/release-luna-frontier.yml の両方から呼ばれる。
# rsync 除外は HOW_TO_RELEASE.md 節5 と整合させること。
#
# 前提:
# - 実行前に bun run build が済んでいること（dist/ が最新）。
# - build.json が更新済みであること（HOW_TO_RELEASE.md 節4）。
# - 生成先 <repo-root>/luna.zip。その後 .gitignore により追跡対象外。

set -euo pipefail

repo_dir=$(cd "$(dirname "$0")/.." && pwd)
if [ ! -f "$repo_dir/dist/.vite/manifest.json" ]; then
  echo "Error: dist/.vite/manifest.json not found. Run 'bun run build' before packaging luna.zip." >&2
  exit 1
fi
tmpdir=$(mktemp -d)
trap 'rm -rf "$tmpdir"' EXIT

mkdir -p "$tmpdir/source" "$tmpdir/luna-frontier"
git -C "$repo_dir" ls-files -z | rsync -a --no-links --from0 --files-from=- "$repo_dir/" "$tmpdir/source/"

rsync -a --no-links \
  --exclude='.git' \
  --exclude='.git/' \
  --exclude='.github/' \
  --exclude='.agents/' \
  --exclude='.claude/' \
  --exclude='.codex/' \
  --exclude='.cursor/' \
  --exclude='.gemini/' \
  --exclude='.opencode/' \
  --exclude='.DS_Store' \
  --exclude='.!*!.DS_Store' \
  --exclude='.tmp*/' \
  --exclude='scratch/' \
  --exclude='scripts/' \
  --exclude='node_modules' \
  --exclude='/.env*' \
  --exclude='wp-config*.php' \
  --exclude='*.pem' \
  --exclude='*.key' \
  --exclude='*.p12' \
  --exclude='*.sql' \
  --exclude='/dist/' \
  --exclude='*.zip' \
  --exclude='production_plugins/' \
  --exclude='/luna-interactive/' \
  --exclude='luna-editor/' \
  --exclude='luna-frontier/' \
  --exclude='src/styles/' \
  --exclude='src/scripts/' \
  --exclude='src/fonts/' \
  --exclude='src/luna/' \
  --exclude='src/*.js' \
  --exclude='plugins/' \
  --exclude='docs/' \
  --exclude='/vendor/' \
  --exclude='tests/' \
  --exclude='test-results/' \
  --exclude='design/' \
  --exclude='mockups/' \
  --exclude='memory/' \
  --exclude='AGENTS.md' \
  --exclude='AGENT.MD' \
  --exclude='AI-AGENTS.md' \
  --exclude='AI.md' \
  --exclude='CHATGPT.md' \
  --exclude='CLAUDE.md' \
  --exclude='DESIGN.MD' \
  --exclude='GEMINI.md' \
  --exclude='STATUS.md' \
  --exclude='NODE-2.0.md' \
  --exclude='NODE-1.3.md' \
  --exclude='STRUCTURAL-REVIEW-1.2.md' \
  --exclude='REFACTORING_PLAN.md' \
  --exclude='NODE_LIBRARY_REGRESSION_PLAN.md' \
  --exclude='1.2*.md' \
  --exclude='AUDIT-2026-11.md' \
  --exclude='SPEC-2026-11-FIX.md' \
  --exclude='TECHNOLOGIES.md' \
  --exclude='skills-lock.json' \
  --exclude='gemini_targets.txt' \
  --exclude='lum-tracking-guard.php' \
  --exclude='package.json' \
  --exclude='bun.lock' \
  --exclude='vite.config.js' \
  --exclude='HOW_TO_RELEASE.md' \
  --exclude='CHANGELOG.md' \
  --exclude='composer.json' \
  --exclude='composer.lock' \
  --exclude='phpunit.xml.dist' \
  --exclude='.phpunit.result.cache' \
  --exclude='.gitignore' \
  --exclude='.gitattributes' \
  --exclude='assets/css/main.css' \
  --exclude='assets/css/material3.css' \
  --exclude='*.ttf' \
  --exclude='*.otf' \
  --exclude='*.woff' \
  --exclude='*.woff2' \
  "$tmpdir/source/" "$tmpdir/luna-frontier/"

# dist is generated and intentionally outside the Git index. Keep its dot-manifest.
rsync -a --no-links "$repo_dir/dist/" "$tmpdir/luna-frontier/dist/"
test -f "$tmpdir/luna-frontier/dist/.vite/manifest.json"
(cd "$tmpdir" && zip -qr "$tmpdir/luna.zip" luna-frontier)
if [ "$(wc -c < "$tmpdir/luna.zip")" -ge 10485760 ]; then
  echo 'Error: luna.zip must be smaller than 10 MiB.' >&2
  exit 1
fi
mv "$tmpdir/luna.zip" "$repo_dir/luna.zip"
