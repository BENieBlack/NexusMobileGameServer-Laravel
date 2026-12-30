# 動画撮影用シード

クライアントの動作確認（タイトル〜ホーム。`NexusMobileGameClient-Godot/docs/design/title-to-home/client_design.md` の 7 節）を動画に撮るために、サーバーの状態を整えるシーダー。

**このフォルダに動画撮影用のものをすべて置く。** 撮影が増えるたびに、このフォルダの中にシナリオを足していく。

## フォルダの構成

| パス | 役割 |
| --- | --- |
| `README.md` | このドキュメント |
| `RecordingSeeder.php` | 入口。既定で流すシナリオの一覧（`defaultScenarios()`）を持つ |
| `RecordingScenarioSeeder.php` | 基底クラス。環境ガード、マーカーの定数、共通の出力 |
| `Scenarios/` | シナリオ（1 クラス 1 場面）。下の一覧を参照 |
| `api/tests/Feature/Recording/` | テスト（フォルダの外。テストの置き場の規約による） |

フォルダの外にあるのは次の 4 つだけ（置き場所を変えられない）: `Makefile` のターゲット、サーバーの `CLAUDE.md` のコマンド表の 1 行、上のテスト、お知らせの本文のサンプル `api/public/information/rec-sample-information-*.html`（静的配信の置き場。規約の `api/public/legal/` と同じ）。シーダーは composer の PSR-4（`Database\Seeders\`）の都合で `database/seeders/` の下に置く必要があり、その配下の `Recording/` を専用フォルダにしている。

## 前提

- `make up` でサーバーが動いていること
- **`make seed`（基本のシード）が済んでいること**（`make migrate-fresh` の後は `make seed` を流す）
- **録画用の版（`7777777777`）が作ってあること**（下の「録画用の版の作り方」）。**撮影にはスプレッドシートを使わない**（人の決定。2026-12-27）。録画用の版は、基底の master DB から `master:rebuild-recording --source=base` で作る。無いと `RecordingDeploySeeder` は何も書かずに中止し、理由を表示する（他のシナリオは流れる。CI・`make seed` は録画用の版を作らない）
- `make seed` は `mst_item__l10n`（アイテムの表示名。`free_diamond`・`gold`・`stamina_50` など `ja`）も入れる。録画用のシナリオは名前を重ねて入れない（`RecordingLoginBonusSeeder` の 5 日目は `item` / `stamina_50` / 1）
- `make migrate-fresh && make seed` で DB を作り直した後は、**もう一度 `make seed-recording` が必要**（動画用の行も消えるため。ケース 10 の注記）。録画用の版の DB・成果物は残るので、`RecordingDeploySeeder` が sys に登録し直す（build し直さなくてよい）
- 実行環境が `local`（開発）または `testing`。それ以外の環境（production など）では、どのシナリオも例外で止まる

## 使い方

| 目的 | コマンド |
| --- | --- |
| 既定のシナリオをまとめて流す | `make seed-recording` |
| シナリオを 1 つだけ流す | `make seed-recording-one SEEDER=<クラス名>`（例: `SEEDER=RecordingMaintenanceOnSeeder`） |
| 動画用のものを消して元に戻す | `make seed-recording-reset` |
| キャッシュを全消去する（開発専用） | `make seed-recording-clear-cache` |

Docker を使わない直接の形は `php artisan db:seed --class='Database\Seeders\Recording\Scenarios\<クラス名>' --force`（実際は `docker compose exec -T api-php` 経由で流す）。

## シナリオ一覧

ケース番号は client_design.md 7-2 の表の `#`。

| クラス（`Scenarios/`） | 内容 | 使うケース | 既定に入るか |
| --- | --- | --- | --- |
| `RecordingDeploySeeder` | **build で作った録画用の版**（`deploy_key = 7777777777`）を sys に登録する（`sys_deploy_master`・`sys_deploy_master_table`・`sys_deploy_asset`・`sys_deploy`。`start_at` は現在）。版の DB も成果物も作らない。成果物（`7777777777_{hash16}/manifest.json`）が無い、または版の DB が実在しないときは、何も書かずに理由を表示して中止する。`start_at` が未来の `sys_deploy`（予約済みの版）があるときも何もしない。詳細は下の「録画用の版と配信ファイル」 | 全ケースの前提、14 | 入る |
| `RecordingAgreementSeeder` | 規約 3 件: 公開済みの必須（`rec-required`）・公開済みの任意（`rec-optional`）・公開日が未来の必須（`rec-future`） | 3, 4, 12, 13, 15 | 入る |
| `RecordingAgreementMultiSeeder` | 必須規約を 2 件足す（`rec-required-2`・`rec-required-3`。公開済み）。`rec-required` と合わせて必須が 3 件になる。`make seed-recording` の後に流す | 規約が複数件 | 入らない |
| `RecordingLoginBonusSeeder` | 通常ログインボーナス `daily_login`（7 日サイクル）を、有効・期間なしで保証する。他の行は消さない | 1, 2, 3, 5, 13 | 入る |
| `RecordingGachaMasterSeeder` | ガチャの mst 8 表（`mst_gacha`・`__l10n`・`_cost`・`_rarity_rate`・`_prize`・`_step`・`_step_bonus`・`_step_bonus_content`）の `rec_gacha_` 行 48 行の**内容の正本**（人の決定 1。2026-12-27。db.md 11.2）。通常（daily_limit 0）・日次上限 10・ステップ式（ステップ 1 は 1 回、2 は 10 回）・確定枠 `choice`（候補 3 件）・排出率。期間は 2026-01-01〜2099-12-31。**このシーダーは何も書かない**（版の DB は作成後に書き換えない）。録画用の最新の版にこの 48 行が揃っているかを報告するだけ。入れるには運営ツールで新しい版を作る（下の「ガチャの 8 表を含めた録画用の版の出し直し」） | ガチャ（7-3） | 入る |
| `RecordingDiamondSeeder` | 動画撮影のプレイヤーに、ガチャを引ける有償ダイヤを入れる。全シャードの `trx_diamond` の**既存の行**（プレイヤー × platform。行が無いプレイヤーには作らない）の `paid_amount` を 5000 にし、消費（FIFO）が通るよう `trx_diamond_balance` に `billing_platform = Recording` の行（`current_amount` = 5000 − 他の行の残高の合計。下限 0）をそろえる。無償ダイヤ（`trx_item` の `free_diamond`）は触らない。通常ガチャ（有償 1 回 300・10 連 3000）が引ける | ガチャを引く撮影 | 入る |
| `RecordingDiamondLowSeeder` | ガチャ E（足りない）用。有償ダイヤを 500 にする（通常ガチャの 1 回 300 は引け、10 連 3000 は引けない）。`RecordingDiamondSeeder` と同じ行を書き換えるので、E の後は `RecordingDiamondSeeder` を流して 5000 に戻す | E | 入らない |
| `RecordingLoginBonusDisabledSeeder` | `daily_login` を無効にする（ログインボーナスなしの画面用） | ログインボーナスなし | 入らない |
| `RecordingLoginBonusProgressSeeder` | **既存の 1 人のプレイヤー**のログインボーナスの受け取り状況（`trx_login_bonus`・`trx_vip_login_bonus`・`sys_player` の `last_login_at`・`vip_point`）を、番号で選んだシナリオ（1〜8・F2・G）の状態にする。`RECORDING_PLAYER_MY_ID` が無いと何もしない。下の「ログインボーナスのカレンダー」を参照 | ログインボーナスのカレンダー表示（login-bonus-calendar） | 入らない |
| `RecordingMailboxSeeder` | メールボックス（mailbox）の確認用のメール 9 通。mst（`mst_message`・`mst_message__l10n`・`mst_mailbox`・`mst_mailbox_content`。id は接頭辞 `rec_mail_`）と、**`RECORDING_PLAYER_MY_ID` で指した既存の 1 人**の受信箱（`trx_mailbox`）。種類: 未読・既読・受け取り済み・ロック済み・期限が近い（5 分後）・期限切れ（`is_delete = 0`）・論理削除済み・無期限＋添付なし・`content_quantity` が 1 以外。詳細は下の「メールボックス」 | メールボックス（mailbox。設計 `docs/design/mailbox/db.md` 7 節） | 入らない |
| `RecordingNotificationSeeder` | 通知（notification）の確認用の通知 6 件（`trx_notification`。`title` が `[REC]` で始まる）。**`RECORDING_PLAYER_MY_ID` で指した既存の 1 人**のシャードに入る。未読 3・既読 3（個人宛の 5 種を 1 件ずつ＋長い本文 1 件〔既読〕）。`unread_count` は 3。詳細は下の「通知」 | 通知（notification。設計 `docs/design/notification/db.md` 8 節） | 入らない |
| `RecordingNotificationManySeeder` | 通知の 100 件の上限の確認用に、未読の通知 105 件（`[REC] 大量の通知 001`〜`105`）。受け手は `RecordingNotificationSeeder` と同じ。`unread_count` は 105、一覧は新しい 100 件 | 通知の上限（同上） | 入らない |
| `RecordingInformationSeeder` | お知らせ（information）の確認用の行 18 行（`sys_information`。`title` が `[REC]` で始まる）。一覧（`POST /information/list`・login の `information_list`）に出るのは 14 件。公開中・公開前・公開終了・無期限・上限超過（event 12 件）・絶対 URL 1 行を含む。プレイヤーに依存しない（全員共通）。詳細は下の「お知らせ」 | お知らせ（information。設計 `docs/design/information/db.md` 10 節） | 入らない |
| `RecordingInformationAddSeeder` | 「今」公開される 1 行（`[REC] ログイン後に公開するお知らせ`。important・`display_order` 200）を足す。ログイン後に公開されたお知らせが、一覧を開き直すまで反映されないことの確認用（クライアントのケース G）。`RecordingInformationSeeder` の後に、login の後で流す | お知らせのケース G | 入らない |
| `RecordingInformationSampleSeeder` | 見た目の確認用に、カテゴリごと 1 件の実際の告知に近いサンプル 4 行（`[SAMPLE]` 始まり。難易度調整・クリスマスイベント・不具合・メンテナンス。本文は `api/public/information/sample-information-*.html`）。`RecordingResetSeeder` が消す（`RecordingInformationResetSeeder` でも消える） | お知らせの見た目の確認 | 入らない |
| `RecordingMaintenanceOnSeeder` | メンテナンスを有効にする（API が 503 になる） | 8 | 入らない |
| `RecordingMaintenanceOffSeeder` | 動画用のメンテナンスを解除する | 8（解除して再試行） | 入らない |
| `RecordingNotificationResetSeeder` | 録画用の通知（`title` が `[REC]` で始まる全シャードの `trx_notification`）だけを消す。種別ごとのリセット。`RECORDING_PLAYER_MY_ID` は不要 | 通知の撮り直し・開発 DB の後片付け | 入らない |
| `RecordingMailboxResetSeeder` | 録画用のメール（`rec_mail_` の mst と全シャードの `trx_mailbox`）だけを消す。種別ごとのリセット | メールボックスの撮り直し | 入らない |
| `RecordingInformationResetSeeder` | 録画用のお知らせ（`[REC]` と `[SAMPLE]` の `sys_information`）だけを消す。種別ごとのリセット | お知らせの撮り直し | 入らない |
| `RecordingResetSeeder` | マーカー付きの行（録画用のメール `rec_mail_` の mst・全シャードの trx、録画用のお知らせ `[REC]` の `sys_information`、録画用の通知 `[REC]` の全シャードの `trx_notification` を含む）と、録画用のデプロイ（`deploy_key = 7777777777` の行と成果物 `7777777777_*`。版の DB は残す）を削除し、メンテナンスを解除し、`daily_login` を有効に戻す | 規約なしに戻す・撮影の終わり | 入らない |

**リセットの使い分け**: 全部まとめて戻すときは `RecordingResetSeeder`（`make seed-recording-reset`）。通知・メール・お知らせの 1 種別だけ消したいときは、種別ごとの `Recording*ResetSeeder`（`make seed-recording-one SEEDER=RecordingNotificationResetSeeder` など。`RECORDING_PLAYER_MY_ID` は不要で、マーカーで全シャードから消す）。種別ごとのリセットは、その種別以外（規約・メンテナンス・デプロイ・他の種別）を消さず、`daily_login` やキャッシュも触らない。削除の中身は `RecordingScenarioSeeder` の protected メソッドで、`RecordingResetSeeder` と共有する。

### 既定に入れない理由

API を止める（メンテナンス）、画面を変える（ログインボーナス無効・規約を複数件にする）、データを消す（リセット）ものは、撮影の途中で意図せず流れると他の撮影を壊す。必要なときだけ `seed-recording-one` で流す。

## client_design.md 7 節のケースとシナリオ

サーバーの状態に関するケースだけを載せる（クライアントの保存・停止・429 などはサーバーのシードでは作らない）。

| ケース | サーバーの状態 | 流すシナリオ |
| --- | --- | --- |
| 1 | 規約なし、ログインボーナスあり | `seed-recording-reset` の後に `RecordingLoginBonusSeeder`（規約は入らない）。デプロイが空なら `RecordingDeploySeeder` も（リセットは録画用の `sys_deploy` を消すので、流し直す） |
| 2 | 同上（同じ端末の 2 回目） | 1 と同じ |
| 3, 4 | 必須規約が 1 件 | `make seed-recording`（`RecordingAgreementSeeder` を含む） |
| 5 | ログインボーナス 2 日目 | `RecordingLoginBonusSeeder`。`sys_player.last_login_at` の調整は別途（シード対象外） |
| 8 | メンテナンス 503 | `RecordingMaintenanceOnSeeder` → 撮影 → `RecordingMaintenanceOffSeeder` |
| 12, 13 | 規約が 1 件ある | `make seed-recording` |
| 15 | 規約が 1 件ある | `make seed-recording` |
| メールボックス（mailbox。専用の番号は無い） | 受信箱に 9 通（未読・既読・受け取り済み・ロック・期限間近・期限切れ・削除済み・無期限・数量≠1） | `make seed-recording-one SEEDER=RecordingMailboxSeeder RECORDING_PLAYER_MY_ID=<my_id>`（下の「メールボックス」） |
| 通知（notification。専用の番号は無い） | 通知 6 件（未読 3・既読 3・長い本文 1 件を含む）。上限の確認は 105 件 | `make seed-recording-one SEEDER=RecordingNotificationSeeder RECORDING_PLAYER_MY_ID=<my_id>`（上限の確認は `RecordingNotificationManySeeder`。下の「通知」） |
| お知らせ（information。ケース A〜H はクライアント設計 `docs/design/information/client_design.md` 7-3 節） | 18 行（一覧に出るのは 14 件） | `make seed-recording-one SEEDER=RecordingInformationSeeder`（下の「お知らせ」）。ケース G は続けて `RecordingInformationAddSeeder` |
| 規約が複数件（7-2 の表に専用の番号は無い。規約画面の複数件表示の確認用） | 必須規約が 3 件（`rec-required`・`rec-required-2`・`rec-required-3`） | `make seed-recording` → `make seed-recording-one SEEDER=RecordingAgreementMultiSeeder`。1 件に戻すときは `seed-recording-reset` の後に `make seed-recording` |
| ログインボーナスなし | `daily_login` が無効 | `RecordingLoginBonusDisabledSeeder` |
| 14 | 未取得の版の配信ファイル（mst の全テーブル）がある。クライアントは同梱の版のまま取りに行く | `make seed-recording`（`RecordingDeploySeeder` を含む） |
| 6, 7, 9, 10, 11 | サーバーのシードでは作らない（停止・応答の差し替え・保存データの操作・配信ホストの不通） | なし |

## 録画用の版と配信ファイル（`RecordingDeploySeeder`）

home-player-info の動画（スタミナ最大値と回復間隔のマスター差分）を撮るため、録画用の版は mst の全テーブルの配信ファイルを持つ。設計は `docs/design/master-distribution/db.md` 11.2・3.5、`sequence.md` 7 節（R19。人の決定。2026-11-24）。

- **録画用の版は運営ツールの build で作る**（シーダーは作らない）: `MASTER_DEPLOY_FIXED_KEY=7777777777` を設定して `master:build`（または画面）を実行する。版の DB は `{APP_NAME}-{env}-master-7777777777-{hash 先頭 16 文字}`、成果物は `tool/public/masterdata/7777777777_{hash16}/`（`manifest.json`・配信 SQLite）。T が `7777777777` なので、開発・LD の行は畳みに入らず、本物の行 + 録画用の行だけの版になる。build は `start_at` 省略で sys にも登録するので、通常はそれだけで録画用が最新になる。旧方式（シーダーが基底 DB の現在の行から版を作る `RecordingMasterExporter`）は廃止した。
- **シーダーの出番**: `make migrate-fresh` などで sys だけが消え、版の DB と成果物が残ったときの登録のやり直し。`7777777777_*` の成果物が複数あるときは `manifest.json` の `built_at` が最新のものを使う（決定。db.md 11.2）。同じ `(deploy_key, hash)` の `sys_deploy_master` があれば再利用し、`sys_deploy` を有効にして `start_at` を現在にする。他のキーの行は触らない。
- **中止（何も書かない）する条件**: ① 成果物が無い ② 最新の成果物の版の DB が実在しない（古い版にはフォールバックしない）③ `start_at` が未来の `sys_deploy`（予約済みの版）がある（決定。db.md 11.2。予約の版が `start_at` に達すると録画用が黙って無効になるため）。①② はシートを使える環境で build が要る旨を表示する。例外にはしない（CI・`make seed` を失敗にしない）。
- **本番ガード**: `APP_ENV=production` では何もせず例外で止まる（予約帯。`DeployKeyConst::RESERVED_FLOOR` 以上のキーを使うため）。
- **手順**（Nexus の `docs/workflow/recording.md` と同じ）: シートを使える環境で、**本物の版の登録の後に**録画用を build する → `make seed-recording`。**本物の build（`start_at` = 現在）があとから走ると、録画用は黙って無効になる**（build に予約を見る保護は無い）。そのときは録画用を build し直すか `make seed-recording-one SEEDER=RecordingDeploySeeder`（`start_at` を現在にし直す）。
- **最新になる条件**: version API は `start_at` が現在以前の有効なデプロイのうち `start_at` が最新のものを選ぶ（`deploy_key` の大小は効かない。db.md 3.3）。`start_at = 現在` で登録するので、本物があっても録画用が最新になる。録画用が最新の間は、本物のデプロイの配信ファイルは `master.tables` に出ない。元に戻すには `make seed-recording-reset`（下の「冪等性」参照）。
- **置き場**: `config('recording.masterdata_dir')`（env `RECORDING_MASTERDATA_DIR`、既定 `/var/www/tool-masterdata`）。`docker-compose.yml` で `./tool/public/masterdata` を api-php にマウントしてあり、シーダーはここの成果物を読むだけ（書かない）。クライアントは tool-web（:8091）から取得する。マウント元が無いまま `make up` すると Docker が root 所有で作り、運営ツールが書けなくなるので、先に `mkdir -p tool/public/masterdata` する。
- **リセット**（`RecordingResetSeeder`。決定。db.md 11.2）: build の行には `[REC]` が付かないので、`deploy_key = 7777777777` の `sys_deploy`・`sys_deploy_master`（と `sys_deploy_master_table`）・`sys_deploy_asset` と、成果物 `7777777777_*` を消す。別のキーの `sys_deploy` が指す master / asset は残す。**版の mst DB は消さない**（db.md 4.6 の掃除に任せる）。`sys_deploy` を消すと前の版が最新に戻る。
- キャッシュ: 登録・リセットの後に、API が読む `sys_deploy` の schedule キー（`SysDeployRepository::scheduleCacheKey()`。廃止した旧キーも併せて）・`deploy_key`・`id` のキャッシュを消す。
- 再利用する master の `mst_dropped_at` が入っている、または `mst_database` が命名から導いた名前と違うときは、実在を確認した版の DB に行を揃える（tool の R1 と同じ）。
- リセットは、残した master（別キーの `sys_deploy` が指すもの）の成果物ディレクトリと、シンボリックリンクの `7777777777_*` の中身は消さない。

### ガチャの 8 表を含めた録画用の版の出し直し（`make recording-gacha-delivery`）

録画用の版の配信ファイルにガチャの 8 表を入れる（人の決定。2026-12-27。方法 (b)。db.md 11.2）。版の DB・配信ファイルは作成後に書き換えず hash は内容から決まるので、**新しい版を作って登録する**。

1. 前提（R60。既定の経路）: `make seed` 済み・`make migrate` 済み（基底 DB に 8 表がある）。録画用の版が無くてもよい（`SOURCE=base` で基底から作る）。
2. `make recording-gacha-delivery`（既定は `SOURCE=base`。検査だけは `DRY_RUN=1`。既存の録画用の版から出し直すときだけ `SOURCE=recording`）。api の `php artisan recording:export-gacha-master`（`RecordingGachaMasterSeeder::rows()` の JSON）を、tool の `master:rebuild-recording --rows-file=-` に渡す。
3. tool は、現在の録画用の版の DB（ガチャ以外の表は build のまま）を作業用 DB に写し、8 表の `rec_gacha_` の行だけを入れ替え、成果物（配信 SQLite・`manifest.json`）と新しい版の DB を作り、`sys_deploy_master`・`sys_deploy_master_table`・`sys_deploy_asset`・`sys_deploy` に `start_at` = 現在で登録する。古い録画用の版は残る（掃除は `master:cleanup`）。内容が同じなら hash も同じで、新しい版は作らず切り替え行だけが増える（冪等）。
4. 最新の成果物の判定は `manifest.json` の `built_at`（`RecordingDeploySeeder` が選ぶ版と一致する）。出し直しの後に `make seed-recording` を流しても、登録済みの版が再利用される。
5. 拒否される場合: role が build でない・`MASTER_DEPLOY_FIXED_KEY` が `7777777777` でない・本番/staging・元の録画用の版が無い（または DB が使えない・スキーマ版が基底と違う）・`start_at` が未来の切り替え行がある。失敗しても、作った DB だけを DROP し、sys には登録しない。
6. **シートを使えない環境（基底の master DB から作る）**: `make recording-gacha-delivery SOURCE=base`（tool の `master:rebuild-recording --source=base`。人の決定。2026-12-27。**仮置き**）。録画用の版が build 済みでなくてもよい。現在の録画用の版の DB ではなく、**基底の master DB**（`{APP_NAME}-{env}-master`。`make migrate`・`make seed` の内容）の全 `mst_` 表を作業用 DB に写し、8 表の `rec_gacha_` の行（48 行）を入れ替えて、新しい版を作る。以降（成果物・版の DB の確定・sys への登録。`start_at` = 現在・`deploy_key = 7777777777`）は上と同じで、古い録画用の版は書き換えない。同じ内容なら版は増えない。基底の master DB が無い・`mst_` の表が無い・ガチャの 8 表が無い（`make migrate` 前）ときは、何も作らず `[中止]` と理由を出して終了コード 4 で止まる。拒否の条件（role・固定キー・本番/staging・予約済みの版）は 5 と同じ。基底の行の `deploy_key` は `make seed` の値のまま（録画用の版には本物と録画用の区別が無くなる）。
7. 内容を変えたとき（`rows()` を直したとき）も同じコマンドで新しい版になる。元の状態に戻すには `make seed-recording-reset`（録画用の行と成果物を消す）。

## ログインボーナスのカレンダー（`RecordingLoginBonusProgressSeeder`）

カレンダー表示（login-bonus-calendar）の撮影では、「N 日目まで受け取り済み」「VIP の再受け取り」など、**特定のプレイヤーの状態**が要る。他のシナリオと違って、**既存プレイヤーの trx・`sys_player` を書き換える**（trx にはマーカー列が無いので `RecordingResetSeeder` では戻らない）。対象は環境変数で明示した 1 人だけ。設計は Nexus の `docs/design/login-bonus-calendar/`（サーバー側 `docs/design/login-bonus-calendar/db.md` 6 節）。

クライアントの `--e2e-reset` は毎回新しいプレイヤーを作るので、次の手順で使う。

1. クライアントを `--e2e-reset` で 1 回起動し、プレイヤーを作る（sign_up まで進めばよい）。画面などから `my_id` を控える（`sys_player.my_id`）
2. 撮りたい状態の番号を選んで流す。`make seed-recording` と `RecordingLoginBonusSeeder`（`daily_login` が有効）が済んでいること。
   ```
   make seed-recording-one SEEDER=RecordingLoginBonusProgressSeeder \
     RECORDING_PLAYER_MY_ID=<my_id> RECORDING_LOGIN_BONUS_SCENARIO=2
   ```
3. クライアントでログイン（ホームへ進む）して撮る。別の状態を撮るなら、番号だけ替えて 2 から繰り返す（何度流しても同じ結果で、上書きする）
4. 新しい `--e2e-reset`（新しいプレイヤー）で撮り直すときは、1 からやり直す（新しい `my_id` を控える）

| 番号 | 状態 | 撮れるもの |
| --- | --- | --- |
| `1` | 初回（行なし・`last_login_at = null`） | 通常・VIP とも 1 日目が配られ、スタンプを再生する |
| `2` | 3 日目まで受け取り済みの翌日 | 4 日目が配られる |
| `3` | 同じ日の 2 回目（4 日目を今日配布済み） | 配られず、スタンプは再生しない（配布済みの表示） |
| `4` | 6 日目まで受け取り済みの翌日 | 7 日目が配られる |
| `5` | 7 日目まで受け取り済みの翌日 | 1 日目に戻る |
| `6` | VIP の段なし（今のレベルの VIP マスターを無効化） | VIP の段が出ない（通常だけ） |
| `7` | VIP だけ今日の段でない（通常は今日配布済み） | VIP の段が「今日の分は未配布」 |
| `8` | VIP の再受け取り（レベルが上がった状態。**`last_login_at` は今日**） | 再受け取りのボタンが出て、押すと配られる。`last_login_at` を今日にするのは、ログインで新しい日の分が配られて「今日の段」の前提（再受け取りの条件）が崩れないようにするため |
| `F2` | 通常のマスターが無効で VIP だけある（`daily_login` を無効化） | 通常の段が出ない・VIP の段は出る |
| `G` | 通常・VIP の両段が今日の段でない（`last_login_at` は今日） | 両段とも「今日の分は未配布」 |

- `6`・`F2` はマスターを変える。戻すには別の番号（`1` など。`daily_login`・今のレベルの VIP マスターを有効に戻す）か、`RecordingLoginBonusSeeder`・`seed-recording-reset` を流す
- `RECORDING_PLAYER_MY_ID` が無い・該当プレイヤーがいない・番号が不明のときは、何も書かずに警告を出して終わる
- 「今日」は、その時のサーバーの時刻と `DAY_START_TIME` によるゲーム日。日をまたいで撮ると、`3`・`7`・`8`・`G` は「前日」の状態になるので、撮影の直前に流す

## メールボックス（`RecordingMailboxSeeder`）

メールを作る処理が本体に無いので、メールボックスの確認・撮影にはこのシーダーが要る。設計は `docs/design/mailbox/db.md` 7 節。`RecordingLoginBonusProgressSeeder` と同じく、**既存の 1 人のプレイヤーの trx に行を足す**ので、既定のシナリオには入れない。

1. クライアントを `--e2e-reset` で 1 回起動してプレイヤーを作り、`my_id` を控える
2. 流す（何度流しても同じ。状態を初期値に戻し、期限を今からの相対に取り直す）:
   ```
   make seed-recording-one SEEDER=RecordingMailboxSeeder RECORDING_PLAYER_MY_ID=<my_id>
   ```
3. 撮り終えたら `make seed-recording-reset`（`rec_mail_` の mst と全シャードの trx を消す。受け取りで付与されたものは戻らない）

`RECORDING_PLAYER_MY_ID` が無い・該当プレイヤーがいないときは、mst だけ入れて trx は書かず警告を出す。

| `mst_mailbox_id`（`rec_mail_` の後） | 状態 | 一覧 | 添付 |
| --- | --- | --- | --- |
| `unread` | 未読（system / normal） | 出る | gold 1000 |
| `opened` | 既読（system / important） | 出る | free_diamond 100 |
| `received` | 受け取り済み（reward / normal） | 出る | stamina_50 1 |
| `locked` | ロック済み・既読（system / urgent） | 出る | gold 5000 |
| `expiring` | 期限が 5 分後（reward / important） | 出る（5 分後から出ない） | gold 300 |
| `expired` | 期限切れ（`expires_at` が過去・`is_delete = 0`。バッチ前） | 出ない。受け取りは MAILBOX_EXPIRED | gold 200 |
| `deleted` | 論理削除済み（`is_delete = 1`） | 出ない。受け取りは MAILBOX_NOT_FOUND | gold 200 |
| `no_expiry` | 無期限（`expires_at` NULL）・添付なし（friend / normal） | 出る | なし |
| `multi_quantity` | 未読・`content_quantity` が 1 以外（reward / important） | 出る | gold（10 × 3 = 30）・stamina（5 × 2 = 10） |

- 冪等のマーカー: `trx_mailbox.id` は AUTO_INCREMENT なので、`(sys_player_id, mst_mailbox_id)` で `updateOrInsert` する。目印は `mst_mailbox_id` の接頭辞 `rec_mail_`
- mst は `master` 接続の既定 DB に書く。artisan（シーダー）の `master` 接続は基底 DB（`{APP_NAME}-{env}-master`）を指す。API はリクエストごとに、いまの版の mst DB へ接続を切り替えて読む（`CurrentMasterVersion`）。
  - **基底 DB に入れた行は、build した版の DB には入らない**。tool の `MasterVersionDatabase::createFromBase` が基底から複製するのは表定義だけで、行は `loadFolded` が build の折り畳み結果（シートの採用行）から入れる。
  - したがって API から見えるのは、**いまの版が基底 DB のときだけ**（いまの開発 DB は、最新の版が基底 DB を指す）。いまの版が別の DB（build した録画用の版など）のときは、その版の mst DB へ別途入れる必要がある（このシーダーはやらない）。
- カテゴリは system・reward・friend、優先度は normal・important・urgent の 3 種。送信者は system。`custom_params` を使うテンプレートは入れない

## 通知（`RecordingNotificationSeeder`・`RecordingNotificationManySeeder`）

通知を作る処理は、フレンド・ギルドの操作の裏で動くジョブしか無く、確認・撮影用に 1 人へまとめて入れるにはこのシーダーが要る。設計は `docs/design/notification/db.md` 8 節。`RecordingMailboxSeeder` と同じく、**既存の 1 人のプレイヤーの trx に行を足す**。ホームの未読バッジなどに影響するので、既定のシナリオには入れない。

1. クライアントを `--e2e-reset` で 1 回起動してプレイヤーを作り、`my_id` を控える
2. 流す（何度流しても同じ。既読の状態と日時を初期値に戻す）:
   ```
   make seed-recording-one SEEDER=RecordingNotificationSeeder RECORDING_PLAYER_MY_ID=<my_id>
   # 100 件の上限の確認（未読 105 件。先に seed-recording-reset で通知を空にしてから）
   make seed-recording-one SEEDER=RecordingNotificationManySeeder RECORDING_PLAYER_MY_ID=<my_id>
   ```
3. 撮り終えたら `make seed-recording-reset`（`[REC]` で始まる `trx_notification` を全シャードから消す）。0 件の空表示は、reset の後（または別のプレイヤー）で撮る

`RECORDING_PLAYER_MY_ID` が無い・該当プレイヤーがいないときは、何も書かず警告を出す。

- `RecordingNotificationSeeder`（古い順に入れる。一覧は新しい順）: 却下（既読）・承認（既読）・加入申請の長い本文（既読。改行・折り返し）・フレンド承認（未読）・加入申請（未読）・フレンド申請（未読）。`payload` は許可リストの形（`sys_friend_apply_id`、`sys_guild_apply_id`・`sys_guild_id`。値は実在しない ID）。未知の種別の行は入れない（`list` が 500 になるため）
- `RecordingNotificationManySeeder`: `friend_apply_received` の未読 105 件。一覧に出るのは新しい 100 件（`006`〜`105`。`001`〜`005` は出ない）
- 冪等のマーカー: `trx_notification.id` は AUTO_INCREMENT なので、`(sys_player_id, title)` で `updateOrInsert` する。目印は `title` が `[REC]` で始まること

## お知らせ（`RecordingInformationSeeder`）

お知らせは `sys_information`（sys DB。全員共通）に運営が直接登録する運用データで、登録する画面・API が本体に無い。確認・撮影にはこのシーダーが要る。設計は `docs/design/information/db.md` 10 節。プレイヤーに依存しないので `RECORDING_PLAYER_MY_ID` は要らない。login の応答に一覧が載り、ホームの未読バッジが出て他の撮影の画面が変わるので、**既定の `make seed-recording` には入れない**。

1. 流す（何度流しても同じ 18 行・同じ `id`。`id` を保つのは、端末の既読が `id` を鍵にするため）:
   ```
   make seed-recording-one SEEDER=RecordingInformationSeeder
   ```
2. クライアントで login → ホームの「お知らせ」から一覧を開く
3. ケース G（ログイン後に公開されたものは、一覧を開き直すまで反映されない）: login した**後**に `make seed-recording-one SEEDER=RecordingInformationAddSeeder` を流し、一覧を開き直すと先頭に 1 行増える
4. 撮り終えたら `make seed-recording-reset`（`[REC]` の行がすべて消える。**リセットして入れ直すと `id` が変わる**ので、端末の既読は一覧に無い ID として捨てられる）。「全体が 0 件」の空表示は、リセットの後に撮る

**行・本文・並び**（`display_order` は大きいほど先。日時は UTC。すべて固定値で、現在に依存しない。`start_at` が `2020-01-01` のものは「遠い過去」）:

| タイトル（`[REC] ` の後） | category | `display_order` | 公開期間 | 本文（`url`） | 一覧 |
| --- | --- | --- | --- | --- | --- |
| 重要なお知らせ 1（長い本文） | important | 100 | 無期限 | **サンプル 2（長い本文）** | 出る（1 番目） |
| 重要なお知らせ 2 | important | 50 | 〜2099-01-01 | サンプル 1 | 出る |
| 重要なお知らせ（公開前） | important | 0 | 2099-01-01〜 | サンプル 1 | 出ない（公開前） |
| メンテナンスのお知らせ（公開終了） | maintenance | 0 | 2020-01-01〜2020-01-02 | サンプル 1 | 出ない（公開終了） |
| イベント 01〜12 | event | 12〜1（01 が 12、12 が 1） | 無期限 | サンプル 1 | **01〜10 が出る。11・12 は出ない**（行は残る） |
| メンテナンスのお知らせ | maintenance | 10（start_at 2025-06-01） | 無期限 | **絶対 URL**（下） | 出る |
| 不具合のお詫び | bug | 3 | 無期限 | サンプル 3（リンク） | 出る |
| ログイン後に公開するお知らせ（`RecordingInformationAddSeeder`） | important | 200 | 今から無期限 | サンプル 1 | 流した後に出る（先頭） |

- **本文のサンプル**（`api/public/information/`。許可タグだけ。検査は `RecordingTermsHtmlTest`。取得は `GET http://localhost:8090/information/…`）:

  | サンプル | url | 内容 |
  | --- | --- | --- |
  | 1（標準） | `/information/rec-sample-information-1.html` | 見出し・段落・リスト・太字・強調 |
  | 2（長い本文） | `/information/rec-sample-information-2.html` | 段落が 15 個。**スクロールの確認用（長い本文の行は「重要なお知らせ 1」だけ）** |
  | 3（リンク） | `/information/rec-sample-information-3.html` | リンク（`a`）・区切り線（`hr`）・改行（`br`） |

- **絶対 URL の行**（「メンテナンスのお知らせ」の公開中の行だけ）: `http://rec-sample.invalid/information/maintenance.html`。`.invalid` は予約済みで**名前解決が確実に失敗する**ので、本文の取得は必ず（即時に）失敗する。クライアントの「取得に失敗したら既読にしない」確認（F8）に使う。実在するホスト（`example.com` など）にしない
- **event 12 件のうち一覧に入る番号**: `display_order` は通し番号 01 が 12、02 が 11、…、12 が 1。上位 10 件 = **01〜10** が出る。**11（`display_order` 2）・12（同 1）は出ない**
- **一覧（login の `information_list`・`POST /information/list`）の全体の並び**（14 件。`display_order` 降順 → `start_at` 降順 → `id` 降順）: 重要 1（100）→ 重要 2（50）→ イベント 01（12）→ イベント 02（11）→ メンテナンス（10・2025-06-01）→ イベント 03（10）→ イベント 04〜09（9〜4）→ 不具合（3・id が大きい）→ イベント 10（3）。カテゴリをまたぐ同点（メンテナンスとイベント 03 が 10、不具合とイベント 10 が 3）を含む。テストが同じ順を固定している（`RecordingInformationTest`）
- 冪等のマーカー: `title` が `[REC]` で始まる行を、`title` をキーに `updateOrInsert`
- 運営の行が既にあると、それも一覧に出る（`[REC]` の付かない行は消さない・変えない）。撮影前に `sys_information` に他の公開中の行が無いことを確かめる
- 本番では動かない（環境ガード。`local`・`testing` 以外は例外）。録画用の行（`[REC]`）を本番に入れない

### 運営がお知らせを手で登録するとき（SQL の例。運用の資料）

`category` の有効な値は `important`・`event`・`maintenance`・`bug`（綴りの誤り。過去に廃止した `gacha` も同じで出ないの行は一覧に**出ない**。エラーにもならない）。**日時は UTC で入れる**（日本時間で入れると 9 時間ずれる）。`end_at` が NULL は無期限、`end_at` ちょうどの時刻から非公開。一度払い出した `id` は再利用しない（端末の既読の鍵）。取り下げるときは行を消さず `end_at` を過去にする。

```sql
INSERT INTO sys_information (title, category, url, display_order, start_at, end_at)
VALUES ('メンテナンスのお知らせ', 'maintenance', 'https://cdn.example.invalid/information/2026-12-05-maintenance.html', 100, '2026-12-05 00:00:00', '2026-12-12 00:00:00');
```

一覧に出るのはカテゴリごとに公開中の上位 10 件（`display_order` 降順 → `start_at` 降順 → `id` 降順）。10 件を超えた古いものは出ない（行は残る）。

## 動画撮影の標準手順の例

### 規約が複数件（必須 3 件）→ 同意 → ホーム

1. `make seed-recording`（`rec-required` を含む既定のシナリオ）
2. `make seed-recording-one SEEDER=RecordingAgreementMultiSeeder`（必須を 3 件にする。何度流しても 2 件足すだけ）
3. クライアントを `--e2e-reset` で起動し、規約が 3 件出る画面を撮る
4. 撮り終えたら `make seed-recording-reset`（マーカー付きの 5 件がすべて消える）

### 新規ユーザーで規約あり → ログインボーナス → ホーム（ケース 3）

1. `make seed-recording`（デプロイ・規約・ログインボーナスを入れる）
2. クライアントを `--e2e-reset` で起動して撮影する
3. 撮り終えたら `make seed-recording-reset`

### メンテナンス 503 → 解除（ケース 8）

1. `make seed-recording-one SEEDER=RecordingMaintenanceOnSeeder`
2. クライアントを起動して、メンテナンス表示と「再試行」を撮る
3. `make seed-recording-one SEEDER=RecordingMaintenanceOffSeeder`
4. 再試行してホームまで進むところを撮る

### ガチャの撮影の版（ケース L・N）

録画用の版の種類を切り替えて撮る。版は `make recording-gacha-delivery` で新しく作り、開始日時の順で最新になるので、切り替えは「作る」だけで行える。

| 版 | 指定 | 撮るケース |
| --- | --- | --- |
| 通常 | `make recording-gacha-delivery`（`VARIANT` なし） | A〜K・M など |
| 期間切れ | `make recording-gacha-delivery VARIANT=expired` | L（期間外。一覧から消え、押すと 19003） |
| 空 | `make recording-gacha-delivery VARIANT=none` | N（開催中のガチャが無い） |

撮ったら、**必ず通常の版をもう一度作る**（`make recording-gacha-delivery`）。戻し忘れると、以降の撮影がガチャ無しになる。

## シナリオの足し方

1. `Scenarios/` にクラスを作る。`RecordingScenarioSeeder` を継承し、`apply()` だけを書く（`run()` は環境ガード付きで固定）。クラスの冒頭に、目的・使うケース・冪等性・副作用を日本語で書く
2. 既定で流したいものだけ `RecordingSeeder::defaultScenarios()` に足す（入れないものは `seed-recording-one` で流す）
3. 動画用の行にはマーカー（下）を付け、`RecordingResetSeeder` がその行を消せるようにする。新しい種類のテーブルを使うなら、Reset の削除にも足す（削除は `RecordingScenarioSeeder` の protected メソッドに置き、`RecordingResetSeeder` と種別ごとの `Recording*ResetSeeder` の両方から呼ぶ）
4. このドキュメントの「シナリオ一覧」と、必要なら「ケースとシナリオ」の表に足す
5. `api/tests/Feature/Recording/` にテストを足す（2 回流して行数が変わらない、マーカー行だけを作る・消す、既定の一覧に入るか）

## マーカーの規則

動画用の行は目印で見分け、**目印のある行だけを作る・消す**。定数は `RecordingScenarioSeeder` にある。

| テーブル | 目印 |
| --- | --- |
| `sys_agreement` | `version` が `rec-` で始まる（`rec-required` `rec-optional` `rec-future` `rec-required-2` `rec-required-3`。varchar(20) 以内） |
| `sys_maintenance` | `title` が `[REC]` で始まる |
| `sys_deploy` / `sys_deploy_master` / `sys_deploy_asset` | 目印は付けず、`deploy_key = 7777777777`（build の行に `[REC]` は付かない）で引く。`sys_deploy_master_table` はその master を指す行。成果物は `7777777777_*` のディレクトリ |
| `mst_message` / `mst_message__l10n` / `mst_mailbox` / `mst_mailbox_content` / `trx_mailbox` | `id`（`trx_mailbox` は `mst_mailbox_id`、`mst_mailbox_content` は `mst_mailbox_id`、`mst_message__l10n` は `mst_message_id`）が `rec_mail_` で始まる。`trx_mailbox` は `RECORDING_PLAYER_MY_ID` で指した 1 人のシャードにだけ入り、Reset（と `RecordingMailboxResetSeeder`）は全シャードから消す |
| `trx_notification` | `title` が `[REC]` で始まる（`RecordingNotificationSeeder` の 6 件と `RecordingNotificationManySeeder` の 105 件）。`RECORDING_PLAYER_MY_ID` で指した 1 人のシャードにだけ入り、Reset（と `RecordingNotificationResetSeeder`）は全シャードから `title LIKE '[REC]%'` で消す |
| `sys_information` | `title` が `[REC]` で始まる（`RecordingInformationSeeder` の 18 行と `RecordingInformationAddSeeder` の 1 行。`sys_maintenance` の `[REC]` とは別のテーブル）。Reset（と `RecordingInformationResetSeeder`）は `title LIKE '[REC]%'`（と `[SAMPLE]%`）で消す |
| `mst_login_bonus` | 目印なし。`daily_login` の有効フラグだけを切り替える（行は消さない） |
| `trx_login_bonus` / `trx_vip_login_bonus` / `sys_player` | 目印なし。`RecordingLoginBonusProgressSeeder` が、`RECORDING_PLAYER_MY_ID` で指した 1 人の行だけを書き換える（消さない・他のプレイヤーは触らない） |

## 規約の HTML

規約の `url` は `api/public/legal/` のサンプル HTML への相対パス（クライアントが API の origin に付けて取得する）。運用は [docs/api/guides/terms_html.md](../../../../docs/api/guides/terms_html.md)。

| version（`sys_agreement`） | url | ファイル |
| --- | --- | --- |
| `rec-required` | `/legal/terms-of-service-1.0.0.html` | 利用規約（条文 10 条） |
| `rec-optional` | `/legal/privacy-policy-1.0.0.html` | プライバシーポリシー |
| `rec-future` | `/legal/rec-sample-future.html` | 未公開の規約 |
| `rec-required-2` | `/legal/rec-sample-2.html` | 複数件用 |
| `rec-required-3` | `/legal/rec-sample-3.html` | 複数件用 |

シーダーは `url` も更新するので、古い値（以前のダミー URL）の行も流し直せば直る。テストは `api/tests/Feature/Recording/RecordingTermsHtmlTest.php`。

## 冪等性と安全性

- **追加専用・冪等**: 何度流しても同じ結果。既存のシーダー（`truncate` で作り直す）と違い、既存データを消さない。キーで `updateOrInsert` する
- **環境ガード**: `local` / `testing` 以外では例外で止まる。本番に誤って流さないため。シナリオの入口（`run()`）で毎回検査する
- 例外: `RecordingResetSeeder` は、マーカーの無い `daily_login` の `is_active` を true に更新する
- 例外: `RecordingLoginBonusProgressSeeder` は、**環境変数で指した 1 人の既存プレイヤーの trx・`sys_player` を上書きする**（行は消さず、他のプレイヤーは触らない。シナリオ 6・F2 は `mst_login_bonus` / `mst_vip_login_bonus` の有効フラグも切り替える）。冪等だが「既存データを書き換えない」ではないので、既定のシナリオに入れていない
- マスター（`mst_*`）への書き込みは `_BaseMst::allowWrites()` の中だけで行う
- キャッシュ: 503 のミドルウェアは `MaintenanceService` のキャッシュ（既定 60 秒）、version API は Redis のキャッシュ（メンテナンス・切り替え予定〔schedule キー〕とも 3600 秒）を先に見る。`RecordingMaintenanceOnSeeder` / `RecordingMaintenanceOffSeeder` / `RecordingResetSeeder` / `RecordingDeploySeeder` は末尾でこれらを消すので、流した直後に反映される（ケース 8 は On → 撮影 → Off → 再試行で撮れる）。それ以外の手段（SQL など）で DB を直接変えたときは、TTL を待つか `make seed-recording-clear-cache` で消す
- 回復手段（レート制限）: sign_up は IP あたり 10 回/時間・device あたり 3 回/時間で、成否にかかわらず数える。撮影で使い切ったら `make seed-recording-clear-cache`（`cache:clear`）でカウンターごと消せる。**キャッシュを全部消すので local 限定**
- 注意（429 の待ちを短くする）: 撮影・前後比較のときは、`.env`（git 管理外）に `THROTTLE_SIGNUP_RATE_LIMIT_WINDOW`・`THROTTLE_AUTH_RATE_LIMIT_WINDOW`（秒。例 60）を足すと、429 の「あと約 N 秒後に」の N と待ちが短くなる。反映（`make down` → `make up`）・カウンターの消去・撮影後に外す手順・偽の 429（`--e2e-fail-login=429`）が無関係なことは、Nexus の `docs/workflow/recording.md`（2 節「録画」）にある。**本番・共有環境には入れない**
- 注意（規約）: 動画用ではない必須規約が既にあると、それも pending に出る。ケース 1・2 の撮影前に `seed-recording-reset` を流し、他の規約が無いことを確かめる
- 注意（任意規約）: pending は必須規約だけを返すので、`rec-optional` は規約画面に出ない（任意の扱いの確認用の行）
