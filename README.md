# Luna Frontier
### WordPress Theme for Luminous Core

![Version](https://img.shields.io/badge/version-2.1.1-orange?style=for-the-badge)
![License](https://img.shields.io/badge/license-MIT-blue?style=for-the-badge)
![WordPress](https://img.shields.io/badge/WordPress-6.0+-21759b?style=for-the-badge&logo=wordpress)

Material Design 3 の哲学を WordPress テーマに昇華させた、次世代のクリエイティブ・プラットフォーム。  
README は導入と運用ガイドに集中し、リリース履歴は `CHANGELOG.md` に集約します。

## Luna Frontier 2.1

Luna Frontier は Node の子テーマではありません。Node 1.x を起点に発展した、単体で成立する WordPress テーマです。`Template:` ヘッダーは置かず、Node テーマのインストールも不要です。`node_*` / `NODE_*` / `_node_*` などの名前は、既存サイトデータと公開 API の後方互換として残しています。

**2.0.0から独立テーマとしてリリースしています。** 2.0.7を基準に、開発・配布の正本を `master` に統合しました。旧Nodeの履歴は `archive/node-master-2.0.3` に、旧Luna配布ブランチは移行記録として保持します。既存の不変タグとRelease資産は変更しません。

現行の正式配布版は [**2.1.1**](https://github.com/wingzone94/Luna-Frontier/releases/tag/luna-frontier-v2.1.1-20261221T144042Z-09e650e)（2026年12月21日公開）です。Luna Settings は GitHub Release の `luna.zip` と `luna-release.json` を照合します。Release には Luna Library の `node-library.zip`、Luna Interactive の `luna-interactive.zip`、`SHA256SUMS` も含まれます。ブランチ上の `luna.zip` は正式配布物ではありません。

## Luna Frontier 2.0.0の主な変更

- Nodeを親テーマとしない、単体で動作するテーマへ移行。
- ヘッダー検索とSPOTLIGHTナビゲーションを整理し、「過去の特集」へのリンクを追加。
- アイキャッチ未設定時の画像表示を刷新し、安全性を重視した画像検査・修復機能を追加。
- Steam埋め込み、WebP置き換え、OGP設定、AI処理と同梱プラグインを整備。
- Luna専用の不変リリースタグとZIPで配布。旧Nodeの配布物とは分離。

## Luna Frontier 2.0.9〜2.1.1の主な変更

### 2.1.1 — UI・操作性・セキュリティの改善

- 記事一覧・新着・ブログカードの見出しと抜粋の折り返し、カテゴリバッジ、画像表示、日付・メタ情報、記事末の余白を改善。
- ヒーロースライダーの連続操作、表示モードの案内、GAME INFOのストアタブを改善。SPOTLIGHTの特集名はヘッダーで折り返して全文表示。
- Gemini APIキーの送信方式を見直し、エディター・脚注の表示処理、公開APIの濫用対策、入力検証・権限制御などを強化。

### 2.1.0 — 記事編集・閲覧体験の拡張

- コマンド専用コピーブロック、インライン・ブロックスポイラー、記事単位のネタバレ警告を追加。
- SPOTLIGHT 2.0では新しい特集一覧とLuna Libraryとの相互リンクに対応。既存サイトでは管理された移行が完了するまで旧カテゴリと旧URLを維持。
- 2.0.9のスワイプギャラリー・画像スポイラーと、Luna Interactiveの「あわせて読みたい」を継承。

### 2.0.9 — 2.1の機能を先行提供

- 複数画像をまとめるスワイプギャラリーを追加。タッチ操作、矢印ボタン、キーボード操作、画像ごとのキャプション・出典に対応。
- 標準画像ブロックとギャラリーに画像スポイラーを追加。画像の表示・再非表示を切り替え可能。

各バージョンの詳細は [CHANGELOG.md](./CHANGELOG.md) および [2.1.0 リリースノート](./docs/luna-2.1-release-notes.md) を参照してください。

## 主な機能
- **Material You 動的カラー:** アイキャッチ画像やカテゴリ設定からテーマカラーを自動生成。
- **シリーズ（連載）:** 複数記事を連載としてまとめ、目次・前後ナビ・カード上のバナー（現在回/全話数）を自動表示。
- **Luna Library:** 作品・アプリのストアフロント一覧と個別ページ。検索・フィルター・価格履歴、記事からの導線と「この作品に触れた記事」の逆引きに対応。
- **Luna Interactive:** 本文中の「あわせて読みたい」ブロックで関連する記事を表示。予約投稿は公開予定を案内し、公開後はリンク付きカードへ切り替え。
- **SPOTLIGHT 2.0:** 特集一覧とLuna Libraryの相互リンクを提供（既存サイトは移行後に利用可能）。
- **コマンド・スポイラー:** コマンドのコピー、本文・画像のスポイラー、記事単位のネタバレ警告に対応。
- **スワイプギャラリー:** 複数画像を一つのギャラリーにまとめ、タッチ、クリック、キーボードで切り替え。
- **ブログカード / 埋め込み:** 自サイト・他サイトの記事URLを統一デザインのカードに変換（X・YouTube は標準の埋め込みを維持）。
- **インテリジェント詳細検索:** 読了時間、文字数、プラットフォーム、AI生成の有無などで高度な絞り込みが可能。
- **フローティング・ナビゲーション:** 記事ページでの目次アクセス、コメント移動、トップ戻りをスムーズに。
- **プラットフォーム・ブランド連携:** デバイスごとの公式ブランドカラーをUIに反映（Windows, iOS, Android, Nintendo, PlayStation, Xbox）。
- **AI 連携:** Gemini・Qwen・Ollamaなどを共通基盤から利用し、記事要約・ファクトチェック補助・校正を支援。利用できるモデルや機能はプロバイダーの設定・提供状況に依存します。
- **アイキャッチの WebP 置き換え:** アップロードしたアイキャッチを自動で WebP へ置き換え、転送量と LCP を改善。品質は画像ごとに自動決定し、「Luna Settings → 画像圧縮」または投稿編集画面からいつでも手動で実行できます。置き換えで消えた旧 URL は新しい画像へ 301 転送されます。
- **PWA 対応:** オフライン閲覧やホーム画面へのインストールをサポート。

> ネタバレ警告・スポイラーは閲覧時の表示を制御する機能です。公開投稿のREST API全文（`content.rendered`）にはテキストのスポイラー本文が含まれるため、公開前の情報は非公開投稿で管理してください。

## インストール

動作要件: WordPress 6.0以上、PHP 8.1以上。

既存サイトを更新する場合は事前にバックアップを取得してください。Luna Settings からも正式Releaseを確認できます。

1. [Luna Frontier 2.1.1 の Release](https://github.com/wingzone94/Luna-Frontier/releases/tag/luna-frontier-v2.1.1-20261221T144042Z-09e650e) から `luna.zip` をダウンロードする。ZIP内のルートは`luna-frontier/`です。
2. WordPress管理画面の「外観 → テーマ → 新規追加 → テーマのアップロード」から`luna.zip`をアップロードし、「Luna Frontier」を有効化する。既存の同名テーマがある場合は、管理画面の置換確認に従って更新する。
3. 管理画面でバージョン`2.1.1`を確認し、トップページと記事ページを表示確認する。Nodeテーマの追加インストールやBunによるビルドは不要です。

SPOTLIGHT 2.0への移行はテーマ更新とは別に、管理された手順で実施してください。

今後の正式配布版は [Latest Release](https://github.com/wingzone94/Luna-Frontier/releases/latest) から確認できます。

---
**Luminous Core Teams**
*Evolution through Light and Logic.*

## 更新履歴
更新履歴は [CHANGELOG.md](./CHANGELOG.md) を参照してください。
