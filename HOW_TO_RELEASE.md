# Luna Frontier 2.0 リリース手順

このドキュメントでは、WordPressテーマ **Luna Frontier**（独立テーマ）の配布用ZIP (`luna.zip`) を生成し、GitHub Release として公開するまでの手順を説明します。ZIP は配布ブランチへコミットしません。

---

## 概要と重要方針

- **テーマ名**: `Luna Frontier`
- **開発・配布の正本**: `master`（2.0.7を起点とした統合後）
- **配布ZIPファイル名**: `luna.zip`
- **ZIP内ルートディレクトリ**: `luna-frontier/`
- **独立テーマ原則**:
  - Luna Frontier 2.0 は Node の子テーマではなく**完全な独立テーマ**です。
  - `style.css` に `Template:` ヘッダーを**絶対に記述しない**こと。
  - 親テーマ（Node）のインストールは不要で、単体で新規有効化・動作可能であること。
  - 旧Nodeの履歴は `archive/node-master-2.0.3` に保持する。旧Nodeのタグ・配布物を上書きしない。旧版のmaster直参照型更新クライアントはこの移行前に利用状況と互換性を確認すること。

---

# 第1部: Luna Frontier 2.0 リリース手順（現行正本）

## 1. 命名・メタデータの確認

`style.css` のテーマヘッダーが以下の設定になっていることを確認します。

```css
/*
Theme Name: Luna Frontier
Theme URI: https://luminous-core.net/
Author: Luminous Core Teams
Author URI: https://luminous-core.net/
Description: Luna Frontier for Luminous Core. Independent theme descended from Node 1.x. Not a child theme.
Version: 2.0.7
Update URI: https://github.com/wingzone94/Luna-Frontier
Text Domain: node
*/
```

- `Theme Name` は **Luna Frontier** であること。
- `Template:` ヘッダーが存在しないこと。
- リリース対象の PR で `style.css` と `plugins-embedded/node-library/node-library.php` の `Version` をそれぞれパッチ分だけ上げる。Library の `NODE_LIBRARY_VERSION` もヘッダーに合わせる。ワークフローはヘッダーを書き換えない。
- 2.1.0のソースに含む `build.json` の `version` は `style.css` と揃え、未刻印の `build_id` と `built_at` は空にする。`build_id` はワークフローのパッケージ生成時に刻印する。

## 2. アセットのビルド

テーマ内のCSSやJavaScriptを変更した場合は、必ずBunでビルドを実行します。

```bash
bun run build
```

### 注意事項
- `vite.config.js` の出力先は `dist/`。PHP は `dist/.vite/manifest.json` を優先し、契約を満たさないときだけ `assets/.vite/manifest.json` へ戻る。
- フォント（`NotoSansJP-VF.ttf`, `Inter-Regular.ttf` 等）はCDNから取得するため、テーマ内には同梱しません。

## 3. テストと動作検証

ZIP生成前に、すべてのPHPUnitテストと表示確認を通過させる必要があります。

### 3-a. PHPUnitテスト
```bash
composer test
```
特に以下のテストがすべて成功することを確認します：
- `tests/luna-release-package-test.php`
- `tests/node-image-repair-test.php`
- `tests/node-image-repair-ajax-test.php`
- `tests/node-image-retention-test.php`
- `tests/node-image-legacy-retention-test.php`
- `tests/node-theme-update-test.php`
- `tests/node-sslverify-guard-test.php`

### 3-b. ローカル環境（cybernode.local）での表示検査
```bash
bun run verify:visual
```
主要画面（トップ、通常投稿、カテゴリ、日付アーカイブ、検索結果、SPOTLIGHT、404）において、以下の画面幅で表示崩れ・横スクロール・PHPエラーがないことを確認します：
- 1440px（デスクトップ広幅）
- 1280px（デスクトップ標準）
- 1024px（タブレット横 / デスクトップ境界）
- 768px（タブレット縦）
- 390px（スマートフォン）

## 4. build.json の生成契約（CI 自動刻印 / ローカル検証用）

配布 ZIP 生成時は **`style.css` の `Version` と一致する `build.json`** を生成し、リリースを識別できるよう ZIP に同梱します。

- **本番 Release（GitHub Actions）**: `.github/workflows/release-luna-frontier.yml` がワークフロー内で `build.json` を自動生成して `luna.zip` に同梱し、結果を Git へはコミットしません。
- **ローカル ZIP 検証**: ローカルで `luna.zip` と `Luna_Release_Package_Test` を検証する場合のみ、必要に応じて一時的に再生成できます（テスト後に不要な変更を残さないこと）。

```bash
printf '{\n    "build_id": "%s",\n    "built_at": "%s",\n    "version": "%s"\n}\n' \
  "$(date -u +%Y%m%dT%H%M%SZ)-$(git rev-parse --short HEAD)" \
  "$(date -u +%FT%TZ)" \
  "$(grep -m1 '^Version:' style.css | awk '{print $2}')" > build.json
```

## 5. luna.zip の生成

ローカルでのパッケージ生成と CI（`release-luna-frontier.yml`）の正本スクリプト **`scripts/build-luna-zip.sh`** を実行して `luna.zip` を生成します（手順の重複を防ぐため、除外定義は `scripts/build-luna-zip.sh` 側で一元管理します）。

```bash
bash scripts/build-luna-zip.sh
```

### 生成後の必須チェック
1. **ZIP内ルート**: すべてのファイルが `luna-frontier/` 配下にあること。
2. **ZIPサイズ**: 重複フォントを含めず、10MiB未満（通常3〜5MiB）であること。
3. **必須PHPクラス**: `src/Setup/`, `src/Hooks/` などのオートロード対象PHPクラスが含まれていること。
4. **画像修復機構**: `inc/image-repair.php`, `inc/image-repair-admin.php`, `assets/js/image-repair.js` が含まれ、ソースと一致していること。
5. **バージョン照合**: `tests/luna-release-package-test.php` を実行して検証します。
   ```bash
   vendor/bin/phpunit tests/luna-release-package-test.php
   ```

## 6. 配布ブランチへの反映と GitHub Release

1. `bash scripts/build-library-zip.sh` で `production_plugins/node-library.zip` を再生成し、ソース変更と同じ PR にコミットする。`luna.zip` は Git にコミットしない。
2. 作業ブランチから `master` へ PR を作り、Tests が成功してからマージする。
3. `master` へ直接 push しない。旧配布ブランチや旧Nodeの配布物も触らない。
4. マージ後、`master` 上で Actions の **Release Luna Frontier**（`workflow_dispatch`）を実行する。このワークフローが `dist` のビルド、`build.json` の刻印、`luna.zip`、PHPUnit のパッケージ検査、不変タグ、Release を行う。
5. タグは `luna-frontier-v{version}-{build_id}`。既存タグは動かさない。Asset は `luna.zip`、同梱プラグイン全13点の単体ZIP、`luna-release.json`、`SHA256SUMS`。既存クライアント用の `tag`、`version`、`build_id`、`asset`、`sha256`、`plugin_version`、`plugin_sha256` を維持する。Interactive、全プラグインのマニフェスト、出典コミットは追加項目。
6. 正式ワークフローは明示承認後に実行する。マージでSHAが変わった場合は、master上で同一SHAのCIの成功とパッケージ検証を確認してから実行する。タグ作成後はRelease内のZIPと `SHA256SUMS` を照合し、WordPressの更新画面を確認する。

### 2.1.0 配布前チェック

- PR #191とmasterの先端を確認する。候補SHA、PHPUnit・Node・ブラウザ・Preview専用試験の成功／失敗／スキップ件数を記録する。
- 隔離したクリーンなチェックアウトで、通常のテストと表示確認を先に済ませる。同じチェックアウトで `bun install --frozen-lockfile`、`bun run build`、`bash scripts/build-luna-release-assets.sh`、`vendor/bin/phpunit --filter Luna_Release_Package_Test` を実行する。配布候補を既存Releaseへ添付しない。
- ZIPと `luna-release.json` を同じ検証ディレクトリに集めて `shasum -a 256 -c SHA256SUMS`。各ZIPの展開、正しいルート、Vite manifest、全同梱ソースとの一致、テーマZIPの10 MiB未満、Editor・開発依存・リンクの除外を確認する。
- Luna Library 1.7.3、Luna Interactive 1.5.1を先にバージョン照合する。どちらもテーマの2.1.0と独立した版番号。Engine 1.4.0の通常プラグインZIPと、固定SHAで運用するMUローダーは別の配置手順を使用する。
- 2.1.0配布とSPOTLIGHTの切替は個別に判定する。旧特集表示の互換性を確認でき、配布側の条件を満たす場合は、切替を延期してテーマだけ公開できる。移行当日の手順は [SPOTLIGHT運用手順](docs/spotlight-migration-operations.md) を参照。
6. 承認なしにこのワークフローを実行しない。

### 同梱プラグインのWordPress更新

正式配布候補の `luna-release.json` は、`plugins` に全13プラグインのエントリを持つ。キーは `slug/main.php`、値はバージョン、ZIP名、SHA-256。Luna LibraryとInteractiveの既存フィールドも残す。配布前に `bash scripts/build-plugin-zips.sh --list` の全ZIPと `SHA256SUMS` を照合する。

Luna Frontierが有効なサイトでは、通常プラグインとしてインストール済みの対応プラグインはWordPressの「更新」から個別に更新できる。テーマディレクトリにある同梱コピーはテーマ更新で配布する。固定SHAのEngineをMUローダーで運用する場合は、従来どおり運用手順で配置を切り替える。

## 7. 更新判定の整合性確認

WordPress の「ダッシュボード → 更新」で確認します。Luna Frontier は GitHub の最新 Release のタグからバージョンを取得し、Luna Library 単体版は同じ Release の `luna-release.json` にある `plugin_version` を使います。インストール済みのバージョンより新しい場合に、WordPress が対応する ZIP を更新候補として表示します。

初回だけは従来どおり手作業で本番に入れ、次回リリースから標準フローで更新できます。テーマのディレクトリ名は `luna-frontier`、Library 単体版のプラグインファイルは `node-library/node-library.php` です。

---

# 第2部: （参考）Node 1.x 安定版リリース手順

> **履歴資料**: 以下は旧Nodeがmasterにあった時代の手順です。統合後は実行禁止です。記載の旧URLは過去のクライアントの参照先であり、現行の配布契約ではありません。

### Node安定版概要
- テーマ名: `Node`
- 配布ブランチ: `master`
- 配布ZIP: `node.zip`（ZIP内ルート: `Node/`）
- 更新URL: `https://raw.githubusercontent.com/wingzone94/Luna-Frontier/master/style.css`
- ZIP URL: `https://github.com/wingzone94/Luna-Frontier/raw/master/node.zip`

Node安定版をリリースする際は、`node.zip` のルートを `Node/` とし、`master` ブランチの `node.zip` および `style.css` を更新します。
Luna Frontier 2.0 の作業中にこれらを上書きしてはなりません。
