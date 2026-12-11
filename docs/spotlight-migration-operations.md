# SPOTLIGHT 2.0 移行・復旧手順

対象は Luminous Core の2026年12月12日 00:00〜01:00 JSTの計画メンテナンス。12月11日21:00 JSTの判定で、2.1.0配布とSPOTLIGHT切替を個別に決める。以下の本番操作は、その回の作業と署名・配布方式が承認された場合に限る。

## 事前チェックと承認

- 候補のコミットSHA、Engineの実ロード元・ハッシュ、テーマとプラグインのZIP・SHA-256、2.0.9の既存セットを記録する。旧キャッシュ、CDN、外部スケジューラー、配信先の停止・再開権限を確認する。
- 現行同梱のEngineは1.4.0。通常プラグインまたはMUプラグインとしてEngineが先に起動すると、初期化関数とロード済み定数により後続の同梱版を抑止する。旧0.1.0単一ファイルMUが先にロードされた場合はSPOTLIGHT移行機能がない。ヘッダーの版番号のみで判断せず、ファイルパス、ハッシュ、SPOTLIGHT機能識別を照合する。
- **採用方針は、独立したバージョン固定ディレクトリと薄いMUローダー。** テーマを戻しても同じEngineが残る。ローダーは5ファイルのSHAを照合してから1組をロードする。作業時は追加の旧MUローダーが無いことを確認する。代替は通常プラグイン化（更新操作は容易、誤停止とテーマ側フォールバックを別途検証）。同梱のみの場合はテーマ復旧でEngineも同時に戻る。正式版番号、実環境への適用、12番目の単体ZIP追加は別途判定する。現在の11単体ZIP契約を維持する。
- 旧特集の保持期間、新側編集の開始時刻、本番DB復元責任者を決定する。切替から公開判定までは、旧・新特集ともに編集を停止する。新側で既に出所不明の関係がある場合は、隔離コピーで運営者と編集意図を確認する。
- **SPOTLIGHT NO-GO**。最新本番の取得物・別DB復元結果、同一SHAの本番構成リハーサル、改変防止台帳の配置、復旧時間の計測、署名鍵の承認のいずれかが欠ける場合。既存カテゴリ経路が検証済みなら、テーマ単独配布の判定は独立して行う。

### MUローダーの隔離設置

- `plugins-embedded/luminous-core-engine/` の5ファイルを候補コミットから展開し、`mu-plugins/luna-engine-<40桁SHA>/` に置く。ローダーと対象ファイルをWeb実行アカウントから書き換えられないようにする。Engineの正式ZIPは既存の配布契約に含めない。
- WordPressの設定に `LUNA_ENGINE_MU_RELEASE` を置く。`sha` は候補コミットの40桁SHA、`files` は5ファイル名をキーとするSHA-256の対応表。ローダーのコードは [scripts/luna-engine-mu-loader.php](../scripts/luna-engine-mu-loader.php)。
- 既存のMUローダーを保全する。メンテナンス中に旧単一ファイルMUと置き換え、他の名前の旧ローダーを退避する。設定が未定義の初期配置時には新ローダーは何も読み込まない。有効化した設定に不一致があると起動を停止するため、事前に隔離WordPressのCLIとHTTPを通して検証し、旧設定とローダーへ戻せるようにする。
- 運用開始時は `wp eval 'echo LUMINOUS_CORE_ENGINE_FILE, PHP_EOL;'`、`wp luna spotlight audit` と匿名HTTPにより読み込み元と既存経路を確認する。旧テーマへの切り戻しはSPOTLIGHTの公開フラグを戻してから行い、コードと設定を一組として復旧する。

## バックアップと別DB復元

1. 対象の編集・予約公開・外部投稿・ジョブを停止し、書き込みが止まったことを確認する。WP-CLIは常に正しいWordPressルートとURLを明示し、`wp config get WP_ENVIRONMENT_TYPE`、`wp luna spotlight audit --approval-state` の対象を照合する。接頭辞、DB名、実接続先の識別子、site URL、home URL、EngineとコミットSHAを取得物の運用記録に残す。鍵やDB資格情報は残さない。
2. 一貫したDBエクスポートを取得し、テーマ・プラグイン・MUローダー・設定・復旧に必要なメディアを既存バックアップの参照とともに保全する。DB取得物はDB接続アカウントの外の保管先に置く。圧縮アーカイブは `gzip -t`、SHA-256は `shasum -a 256` と `shasum -a 256 -c` で確認する。
3. 対象DBとは異なる空DBに復元する。ネットワークと通知送信を隔離し、本番URLが必要な場合は隔離プロセス内の名前解決で同じURLを再現する。公開サーバーや外部サービスへ接続しない。対象と同じコード・プラグイン・設定を使用し、環境は復元側固有のものを使う。両DBの `audit --approval-state` で対象と復元DBが違うこと、復元した開始時の状態ハッシュと対象側が一致することを確認する。
4. 各操作の直前・直後に状態ハッシュを取り、stage、activate、verify、HTTP検査、rollback、再移行を計測する。全旧特集を比較し、フォートナイトC8S1の公開集合、ID、状態、URL、通常カテゴリ、タグ、主カテゴリ、Library関連、canonical、サイトマップ、構造化データを保存する。非公開と予約投稿は匿名表示とインデックス対象から除外する。公開されている同等の新特集へ旧URLから1回の301で転送し、新URLの200と自己参照canonicalを確認する。新側の公開準備ができていない場合は旧URLの表示とサイトマップ掲載を維持し、下書きの新URLは404のままにする。転送先の統合やURLの廃止は、最新データから作る対応表で個別に承認する。存在しないページは404、切り戻し後は既存旧URLが直接200を返すことを確認する。
5. 別DBでの復元とリハーサルに成功した担当が、復元証跡に署名する。本番側で照合が失敗した場合は作業を止め、原因を記録し、新しい取得物または新しいリハーサルを用意する。

## 保護環境の承認書式と設置案

WordPressの信頼済み設定に `LUNA_SPOTLIGHT_APPROVAL_POLICY` を置く。設定がない、または署名済みファイルを提示していない保護環境は書き込みを拒否する。旧4引数に権限はない。CLIに渡すのは公開鍵・署名・許可証のファイルパスだけ。以下の仕様案は運営者承認待ち。

- ポリシーには `target`（`audit --approval-state` の `target`）、`release_sha`（マージ後の候補40桁）、`engine_dir`（実ロード元の正規化済み絶対パス）、`engine_files`（`luminous-core-engine.php`、`spotlight.php`、`spotlight-rest.php`、`spotlight-migration.php`、`spotlight-approval.php` の順のSHA-256）、`forward_key`、`rollback_key`、`restore_key`（別々のEd25519公開鍵をBase64化）、`backup`、`receipt`、`ledger`（正規化済み絶対パス）を置く。候補SHAとファイルハッシュはCI検証済みリリースから採取する。設定、Engine、取得物、復元証跡の配置は実行アカウントから書き換えられないようにする。
- 復元証跡のペイロードは `format: luna-spotlight-restore-v1`、`result: passed`、`backup_sha256`、`source_target`、`restored_target`、`release_sha` と、`rehearsal.stage`、`rehearsal.activate`、`rehearsal.rollback` の `before_sha256`、`after_sha256`。対象情報のキー順も `audit --approval-state` の出力を保持する。復元鍵で署名する。
- 操作承認のペイロードは `format: luna-spotlight-approval-v1`、`id`（128ビット乱数、32桁小文字hex）、`operation`、`target`、`release_sha`、`features`（昇順の旧特集ID一覧）、`before_sha256`、`after_sha256`、`backup_sha256`、`receipt_sha256`（署名済み復元証跡ファイルのSHA-256）、`issued_at` と `expires_at`（UNIX秒）。全旧特集の一括移行に限定し、署名で特集集合と正確な状態差分を固定する。通常操作の期限は発行から最大1時間。切り戻しは別鍵、別ID、最大7日、当該切替の `activation_id` を追加する。緊急権限を通常操作の失効と切り離す。
- オフラインの署名側で、ペイロードJSONのバイト列を `sodium_crypto_sign_detached` で署名する。実行側に渡すJSONは `payload` と `signature` の2項目で、両方をBase64化する。鍵は取得／復元担当とCLI実行側から分離し、秘密鍵の標準出力、シェル履歴、DB、Git、監査ログへの出力を避ける。個人運営では複数の役割を兼務し、署名はオフライン端末、実行はサイト専用アカウントで行える。
- 台帳ファイルはWebルート外に事前作成し、実行アカウントから親ディレクトリを更新・置換できないようにする。Linuxでは管理者が追記専用属性を設定し（例 `chattr +a`）、実行アカウントに過去行の変更や削除ができないことを実測する。管理者管理の追記専用ストレージにも転送する。PHP側はロックと同期書き込みを行う。追記専用属性や転送はホスト側の配置条件であり、CLIのみでは有効性を確認できない。
- 台帳の `begin` が操作IDを消費し、`ready` は署名した事後状態の一致、`committed` はDB応答での確定を表す。`stopped` または `begin`／`ready` のみの場合は、別接続で永続状態を照合する。切断直前のコミットは結果不明として扱い、同じIDを再利用しない。緊急切り戻しが失敗した場合は公開経路を閉じて復元手順へ進む。ログにはDB本文・認証情報・署名鍵を含めない。

## 現行CLIと実行順序

以下では `wp_live` を `wp --path="$WP_ROOT" --url="$APPROVED_SITE_URL"` に固定したシェル関数とする。ホスト・DB・設定ファイル経路は当回の承認記録で明示する。本番では環境種別を変更しない。

```sh
wp_live luna spotlight audit
wp_live luna spotlight audit --approval-state
wp_live luna spotlight stage --dry-run
wp_live luna spotlight activate --dry-run
# SHA、署名、状態、対象、運営者承認を照合した後、各操作につき個別の許可証を使用する。
wp_live luna spotlight stage --approval="$STAGE_GRANT"
wp_live luna spotlight verify
wp_live luna spotlight activate --approval="$ACTIVATE_GRANT"
wp_live luna spotlight verify
wp_live luna spotlight audit --approval-state
```

`dry-run` は独立した操作名ではない。隔離 local/development では従来どおり `stage`、`activate`、`rollback` を使い、意図的に旧ソースを変更した場合のみ `--refresh-snapshot` を使用する。保護環境の `--refresh-snapshot` は拒否する。保護環境では最終バックアップ取得前に `LUNA_SPOTLIGHT_MIGRATION_FREEZE` と `DISABLE_WP_CRON` を真に設定する。これでテーマ独自の予約公開補完とWordPressによるcron起動を止める。外部スケジューラーや直接のcronエンドポイント、外部投稿キューも別途止める。独立したCLIプロセスで状態ハッシュが一致することを確認してから署名する。公開再開後に設定を復旧し、予約キューを照合する。操作はMySQLの排他ロック下で行い、外部オブジェクトキャッシュを無効にした専用WP-CLIプロセスとInnoDBを使用する。保護環境の全操作と公開フラグ変更は独立トランザクションを要求する。切断後にDB操作を自動再送しない。

## 当日の開始・終了チェック

- **12/11 23:30**。配布・移行の判定、バックアップの復元証跡、2.0.9復旧セット、旧URL・投稿・SEOの比較基準、担当と連絡経路を確認する。予約公開時刻、WP-Cronとサーバーcron、外部自動投稿、Discordキューを確認し、延期対象を記録する。
- **00:00**。承認済みのメンテナンスを開始し、編集、直接REST書き込み、cron起動元、外部連携を停止する。匿名かつキャッシュなしのGET／HEADで503、`Retry-After`、`Cache-Control` を確認する。テーマのメンテナンス画面はREST・cron・管理画面・Ajaxを除外し、設定した復旧予定時刻で自動解除する。停止の継続が必要な場合はエッジ側の明示解除方式を使う。CDN・WP Super Cacheの古い200や503の残留を確認する。
- **00:05**。承認済みテーマ・プラグイン・Engineを適用し、PHP Fatal、読み込み元、旧カテゴリ経路、既存記事、管理画面を確認する。テーマ単独の場合は旧特集経路を再確認する。
- **00:15**。SPOTLIGHTの判定がGOの場合のみ、取得物と署名を再照合してstage／verify／activate／verifyを実施する。必要な前準備が遅れた場合は当日の切替を中止する。
- **00:30**。匿名HTTPとDBの独立照合を終える。旧・新URL、canonical、サイトマップ、記事構造化データ、公開・非公開の扱い、通常カテゴリ、Library関連を比較する。
- **00:40まで**。GO／NO-GOを決める。固定の最終時刻は、隔離で実測した切り戻し・キャッシュ排出・再確認の合計に予備時間を足し、00:55から引いた時刻と00:40の早い方。所要時間を実測できないときは移行NO-GO。
- **00:55**。確認後に公開再開。復旧中であれば503を維持し、公開を再開する前に復旧結果を別接続で照合する。
- **01:00**。エッジ／オリジン、匿名通常アクセス、管理画面、予約公開、cronと外部連携の状態を最終確認する。停止中に期限を迎えたジョブは件数と予定を照合し、対象ごとに順次再開する。Discordは通知済みIDとキューを照合し、二重送信を避ける。

メンテナンスのHTTP仕様は [RFC 9110 §15.6.4](https://www.rfc-editor.org/rfc/rfc9110.html#section-15.6.4) に従う。WP-CronのHTTPと外部起動元は [WordPress Hosting Handbook](https://make.wordpress.org/hosting/handbook/reliability/cron/) を参照。

## 緊急切り戻し

1. 編集・cron・外部連携の停止を維持する。台帳と独立プロセスの `audit --approval-state` で切替が確定したか判断する。DB接続が回復していない、または状態ハッシュが署名と異なる間は自動再試行しない。
2. 新読み取りが確定し、承認済みの戻し条件に一致する場合に `wp_live luna spotlight rollback --approval="$ROLLBACK_GRANT"` を実行する。旧URL直接200、通常カテゴリ200、非公開記事が一覧に出ないこと、公開集合と記事URL・canonicalの一致を別プロセスで確認する。切り戻しは旧読み取りへ戻し、両側の所属と新側編集を保持する。
3. 必要なら旧テーマ・プラグイン・Engine一式を保存時の完全な組に戻す。公開フラグを切り戻してからEngineを戻す。旧版でDBスキーマ互換性を確認できない場合は、別DBへ復元済みの取得物を使い、承認済みの接続切替で復旧する。停止後に書かれた記事・コメント・予約投稿の差分を確認する。
4. WordPress・エッジのキャッシュを消去し、旧URLの200と通常カテゴリの表示を両方の層で確認してから公開する。失敗と復旧の時刻・操作IDを追記する。

## 公開後と2.1.1への引き継ぎ

公開直後、翌朝、翌営業日に、PHP Fatal、HTTP 5xx／404、旧URL転送、canonical・サイトマップ、CDNキャッシュ、Library連携、予約投稿、WP-CronとDiscordの未配信・重複を確認する。検索エンジンが選ぶcanonicalは後日Search Consoleで照合する。

2.1.1以降にiPhone実機のコマンドコピー・貼付、iPhone・iPadのVoiceOverを受け入れる。承認待ちのEngine独立配布と旧カテゴリ保持期間は運営者判断として記録を続ける。

## 共有ホストでの外部台帳方式

追記専用属性を設定できない場合は、運営者のMacで独立した正本を保持する。対象サーバーからアクセスできない専用ディレクトリを使用し、バックアップと鍵の管理は実行アカウントから分離する。サーバー側には新規の空の通常ファイルを用意する。既存の台帳を初期化しない。

1. Macで一度だけ `php scripts/spotlight-witness.php init "$OPERATOR_DIR"` を実行する。出力した専用公開鍵をポリシーと全操作の署名対象に `witness_key` として加える。署名用の3鍵と共用しない。秘密鍵はMacに保管する。
2. 署名済みの同一許可証を両側に置く。Macで `php scripts/spotlight-witness.php run "$OPERATOR_DIR" "$LOCAL_GRANT" ssh -T "$HOST" "$APPROVED_COMMAND"` を実行する。リモートコマンドは対象を固定したWP-CLIの1操作に限定する。標準入出力は応答にも使用する。
3. 各行に直前行の改行込みSHA-256を含める。初行は空文字。Macは履歴末尾、許可証ハッシュ、操作ID、イベント順を照合し、正本を同期保存後に乱数付き要求に署名する。応答がない場合は進行を拒否する。操作後は両台帳のSHA-256と独立したDB状態を照合する。
4. 切断、正本の喪失、双方の不一致は即時停止。確定状態を別接続で特定し、両方の記録を保全する。再送や記録の切り詰めは禁止。ホストの実行コードやポリシーの改ざんには別途、信頼済み取得物との照合が必要。通常方式の許可証を外部台帳運用に混用しない。
