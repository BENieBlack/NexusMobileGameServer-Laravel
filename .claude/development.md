# 開発環境・テスト・静的解析

ローカル環境を立ち上げるとき、テストや静的解析を回すとき、環境まわりで詰まったときに読む。
DB 接続・マイグレーションの置き場所は [database.md](./database.md)、運営ツール固有の話は [tool.md](./tool.md)。

## コンテナとポート

定義は `docker-compose.yml`。

| コンテナ | ホスト側ポート | 役割 |
|---|---|---|
| api-php | - | API（PHP 8.5）。`./api` を `/var/www/html`、`./packages` を `/var/www/packages` にマウント |
| api-web | `${PORT_PREFIX}8090` | API の nginx |
| api-reverb | `${PORT_PREFIX}8080` | WebSocket（Laravel Reverb）。通知をクライアントへ流す |
| api-queue | - | キューのワーカー（`queue:work`、Redis）。通知の保存と Reverb へのブロードキャストを処理する。止まっていると通知が届かない |
| tool-php | - | 運営ツール（PHP） |
| tool-web | `${PORT_PREFIX}8091` | 運営ツールの nginx |
| db-core | `${PORT_PREFIX:-6}3050` | シャード以外の全 DB（admin・tool・system・master の 4 接続）。`{APP_NAME}-{APP_ENV}-admin`・`-tool`・`-system`・`-master` と、testing 用の `nexus-testing-admin`・`nexus-testing-system`・`nexus-testing-master`、tool のテスト用の `nexus-testing-tool-system`・`nexus-testing-tool-master`、版の切り替えのテスト用の 2 つ目の master DB `nexus-testing-master-2026010101-0000000000000000` |
| db-shard1・db-shard2 | `${PORT_PREFIX:-6}3161`・`${PORT_PREFIX:-6}3162` | `-shard` と `nexus-testing-shard`（DB名は全シャード共通）と、`nexus-testing-tool-shard`（tool のテスト用） |
| redis | `${PORT_PREFIX:-6}3790` | キャッシュ（`CACHE_STORE=redis`）。冪等キーやシャード割当のキャッシュもここに入る |

- MySQL の root パスワードは `MYSQL_ROOT_PASSWORD`（既定 `root`）。DB はコンテナ初回起動時に `docker/mysql/init/` のスクリプトが `DB_NAMES` から作る
- 環境変数はリポジトリ直下の `.env` 1つを api と tool が共有する（`.env.example` から作る）。コンテナには読み取り専用でマウントされる
- シャード数は `DB_SHARD_COUNT`（`.env.example` は 2。コンテナも 2 つ）。テストは `phpunit.xml` で 2 に固定している
- シャード以外の接続（`admin`・`tool`・`system`・`master`）は別のままで、接続先ホスト（`DB_ADMIN_HOST`・`DB_TOOL_HOST`・`DB_SYSTEM_HOST`・`DB_MASTER_HOST`）がすべて `db-core`。DB 名はもともと全部違うので 1 つの MySQL に同居できる（`DB_NAMES` で全部渡す）
- コンテナ名は固定していない（`docker-compose.yml` に `container_name` は無い）。Docker Compose が既定でプロジェクト名（ディレクトリ名）を前置した名前を自動生成するため、`docker exec <コンテナ名>` のような直接参照はせず、`docker compose exec <サービス名>` / `docker compose logs <サービス名>` を使う

## 既存の環境を新しい DB 構成へ移す（db-core への集約）

以前は db-admin・db-tool・db-system・db-master・db-shard1〜3 の 7 コンテナだった。今は `db-core`（シャード以外の全 DB）と `db-shard1`・`db-shard2` の 3 コンテナで、ボリュームの名前も中身も合わない（`db_admin_data` など 4 つと `db_shard3_data` は使われなくなり、`db_core_data` が新しく作られる）。既存の環境は作り直す。

1. `docker compose down --volumes --remove-orphans`（古いボリュームと、定義から消えた `db-shard3` などのコンテナを消す。開発データは消える）
2. `.env` を `.env.example` に合わせる: `DB_MASTER_HOST`・`DB_SYSTEM_HOST`・`DB_ADMIN_HOST`・`DB_TOOL_HOST` を `db-core` に、`DB_SHARD_COUNT` を `2` に。`DB_SHARD3_*` の行があれば消す。`PORT_PREFIX` を使っているなら db-core のポートは `${PORT_PREFIX:-6}3050`
3. `api/storage/framework/testing/.migrated`（テスト用 DB のマイグレーションの指紋）を消す。残っていると、DB が空でも「流し済み」と見なされてテスト用 DB にスキーマが入らない
4. `make up` → `make migrate` → `make seed`（初回は「初回セットアップ」の手順どおり）

`.env` はコンテナに bind マウントされているので、書き換えたら `make down` → `make up` が要る。

## 同一ホストで複数チェックアウトを並行実行する場合

このリポジトリを同じホストに複数チェックアウトし、それぞれで `make up` して同時に動かす運用がある
（例: `~/Github/Nexus/NexusMobileGameServer-Laravel/` と `~/Github/Nexus-Claude/NexusMobileGameServer-Laravel/`）。

- コンテナ名・ネットワーク名・ボリューム名は、Docker Compose のプロジェクト名（既定は `docker-compose.yml` があるディレクトリの名前）を前置して自動生成される。**チェックアウト先の末尾ディレクトリ名が同じ**（上の例のように親ディレクトリだけが違う）と、既定のプロジェクト名も同じになり衝突する。`COMPOSE_PROJECT_NAME` を `.env` でチェックアウトごとに別の値に設定し、衝突を避ける
- **ホスト側のポートも明示的にずらす必要がある**。`PORT_PREFIX`（1つの環境変数）を、チェックアウトごとに別の `.env` で異なる値に設定する

```bash
# 2つ目のチェックアウト側の .env に追記する例（1つ目は既定値のまま使う）
COMPOSE_PROJECT_NAME=nexus-server-2
PORT_PREFIX=1
```

`PORT_PREFIX` の有効範囲は 1〜5。api-web・tool-web・api-reverb は `8090` 等が元の値なので、6 にすると `68090` のようにポート番号の上限 65535 を超えて `docker compose config` が失敗する（db系・redis は `63050` 等が元の値で 7 以上が同じ理由で無効）。3つ以上を並行実行するなら、2つ目以降をそれぞれ異なる数字にする（例: 2つ目は `PORT_PREFIX=1`、3つ目は `PORT_PREFIX=2`）。

設定後は `make down && make up`（`.env` を変えたら再起動が要る）。どのチェックアウトがどのポートで動いているか忘れないよう、`.env` に書いた値をメモしておく。
一方だけポートをずらさず両方とも既定値のままにすると、ホスト側ポートの奪い合いで後から起動した方が失敗する（コンテナ自体は別名で2つとも起動してしまうため、`docker compose ps` で意図した方に繋がっているか必ず確認する）。

## デプロイ

`./command/deploy.sh` は、DBを消さずに、最新のコードを反映して API / TOOL を利用できる状態にする（初回構築は下の「初回セットアップ」）。

1. `git pull --ff-only`（ローカルに未コミットの変更があれば中止）
2. `docker compose up -d --build`
3. `composer install`（api・tool）と、npm のビルド
4. マイグレーション（api: sys / mst / trx / log、tool: admin / tool）。シードは流さない
5. キャッシュの破棄、キューワーカーと Reverb の再起動
6. `http://localhost:8090/up`（API）と `:8091/up`（TOOL）が応答するまで待つ

オプション: `--skip-pull` `--no-dev`（本番向け） `--skip-assets` `--skip-migrate`。ヘルスチェック先は `API_URL` / `TOOL_URL` で変えられる。
`php artisan optimize`（`config:cache`）は使えない（`sharding.get_shard_connections` のクロージャを、設定のキャッシュに書き出せないため）。

## 初回セットアップ

`./command/setup.sh`（`make install`）は未検証（「よくある詰まりどころ」参照）。確実なのは次の手順。

```bash
cp .env.example .env          # APP_KEY を設定する（例: base64:$(openssl rand -base64 32)）
make up
docker compose exec -T api-php composer install
docker compose exec -T tool-php composer install
make migrate
docker compose exec -T tool-php php artisan migrate --path=database/migrations/admin --database=admin --force
docker compose exec -T tool-php php artisan migrate --path=database/migrations/tool --database=tool --force
make seed
docker compose exec -T tool-php php artisan db:seed --class=AdminAccountSeeder --force
```

`.env` はコンテナを起動する前に書き終えておく（後述）。

## make コマンド

`Makefile` を参照。主なもの:

| コマンド | 内容 |
|---|---|
| `make up` / `make down` | 起動（`--build` 付き）/ 停止 |
| `make check` | CI と同じ検査（`audit` → `pint-test` → `phpstan` → `test` → `tool-check`）。PR 前に回す。`audit` は新しい脆弱性の勧告が出るとコードを変えなくても落ちるので、そのときは `composer update` で依存を上げる。PR が無い間の勧告は、毎日動く定期ワークフロー（`.github/workflows/dependency-audit.yml`）が検出する |
| `make test` | api の全テスト（Unit / Feature / Architecture / Packages） |
| `make check-quiet` / `make test-quiet` | `check` / `test` と同じ検査。全文は `.make-logs/*.log` に書き、画面には成功の1行か、失敗の詳細と集計だけを出す。エージェントはこちらを使う |
| `make test-unit` / `make test-feature` | そのスイートだけ |
| `make test-fresh` | `migrate-fresh` と `seed` の後に全テスト |
| `make tool-check` | tool の pint --test・phpstan・phpunit。tool のテスト用DBが無ければ先に作る（`make tool-test-db`） |
| `make pint` / `make pint-test` / `make pint-dirty` | 整形 / 検証のみ / 変更ファイルだけ整形（api と packages） |
| `make phpstan` | api + packages の静的解析 |
| `make migrate` / `make migrate-fresh` | sys・mst・trx・log のマイグレーション / 作り直し（tool のDBは含まない） |
| `make seed` | api のシーダー |
| `make coverage` / `make coverage-html` | カバレッジ（テキスト / `api/storage/coverage/index.html`） |
| `make shell` / `make tinker` / `make logs` | api-php のシェル / tinker / ログ |
| `make clean` | ボリュームごと削除し、`api/vendor` も消す |

`./command/sail` は Laravel Sail のラッパー。対象は既定で api-php、`--tool` / `--api` / `--service=名前` か `SAIL_SERVICE` で切り替える。`./command/sail migrate` はエラーで `make migrate` を案内する。`./command/sail up ...` は、起動の前に `docker builder prune -f`（ビルドキャッシュだけ）を実行する。溜まるとディスクが埋まり、MySQL が書けずにテスト用 DB が壊れるため（`make up` は掃除しない）。

## テストの実行

- api 側の `api/phpunit.xml` に4スイートがある: `Unit`, `Feature`, `Architecture`（規約違反を検出するテスト）, `Packages`（`../packages/*/tests`）。パッケージのテストも api-php から回す
- 部分実行:

```bash
docker compose exec -T api-php php artisan test --filter=FriendFlowTest
docker compose exec -T api-php php artisan test --testsuite=Architecture
./command/sail api test --filter=FriendFlowTest     # 引数はそのまま phpunit に渡る
./command/sail tool test                             # tool の phpunit
```

- テストは `nexus-testing-*` の DB を使う。マイグレーションはテスト自身が流す（`api/tests/RefreshMultipleDatabases.php`）。マイグレーションファイルの指紋が変わったときだけ `migrate:fresh` し、指紋は `api/storage/framework/testing/.migrated` に保存される
- テストの時刻は `ClockUtility::setNow()` で固定し、`Tests\TestCase::setUp()` が毎回リセットする。日跨ぎの境界は `phpunit.xml` で `DAY_START_TIME=00:00:00` に固定している

## テスト用の 2 つ目の master DB

版ごとの master DB の切り替えを試すテスト（`api/tests/Feature/MasterVersion/`）は、2 つ目の master DB `{APP_NAME}-testing-master-2026010101-0000000000000000` を使う。`docker-compose.yml` の db-core の `DB_NAMES` が作り、CI は専用の手順で作る。

- DB は MySQL のボリュームの初回作成時にしか作られない。**既存の開発者環境には作られない**ので、次のどちらかをする。
  - `docker compose down -v` でボリュームごと消して作り直す（開発データは `make migrate-fresh` と `make seed` で戻る）
  - 手で作る: `docker compose exec -T db-core mysql -uroot -proot -e 'CREATE DATABASE IF NOT EXISTS `nexus-testing-master-2026010101-0000000000000000` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'`
- スキーマはテストが `ensureAltMstMigrated()`（`RefreshMultipleDatabases`）で作る。DB が無いと、作り方を添えてそのテストだけ失敗する（他のテストは巻き込まない）。
- HTTP を通すテストが sys に版を入れるときは、`mst_database` に実在する DB（基底 DB の名前）を入れる。実体の無い名前だと、ミドルウェアがそこへ切り替えて mst を読めない。時計は基本シードの版の `start_at`（2026-02-22）より後にする。

## 版ごとの master DB の掃除とマイグレーション

マスターデータは、デプロイのたびに版ごとの master DB（`{APP_NAME}-{APP_ENV}-master-{deploy_key}-{HASH16}`）が増える。操作の入口は [tool.md](./tool.md) の `master:*`。

- 古い版の DB の掃除は手動で、tool-php で `php artisan master:cleanup`（付けないと対象の一覧だけ。`--execute` で実行）。保持する直近の版の数などは `tool/config/master_deploy.php`
- `make migrate` / `make migrate-fresh` は基底 DB だけが対象で、版の DB には流れない。`make migrate-fresh` のあとは `make seed` が基底 DB を 1 つの版として sys に登録するので、tool を使わなくても API は動く
- 凍結後に既存の版の DB へスキーマ変更を流すのは `mst:migrate-versions`（api 側）。リリース手順で `make migrate` の後に `docker compose exec -T api-php php artisan mst:migrate-versions` を実行する（`--dry-run` で対象の版と現在の指紋の一覧だけ。1 つの版で失敗しても最後まで流し、失敗した版を一覧にして終了コード 1。tool の build・import の実行中はロックが取れず失敗する。版の DB は作成時に基底の `migrations` 表も複製される。複製が入る前に作った旧版は条件つきで初期化し、合わなければ失敗の一覧に出る）

## カバレッジ

- ドライバは pcov。`docker/api-php/Dockerfile` で `pcov.directory=/var/www` を設定済みで、オプションは要らない。Xdebug は入れていない
- 計測対象は `api/phpunit.xml` の `<source><include>`。パッケージを追加したらここにも足す。足さないとそのパッケージは計測されない
- `--coverage-text` の一覧には一度も読み込まれなかったファイルが出てこない。一覧に無い＝0%と読む。取りこぼしはソースのファイル一覧とレポートを突き合わせて探す

```bash
docker compose exec -T api-php ./vendor/bin/phpunit --testsuite=Packages --coverage-text
docker compose exec -T api-php ./vendor/bin/phpunit --coverage-text=/tmp/cov.txt > /dev/null
docker compose exec -T api-php grep 'App.Adapters' /tmp/cov.txt
```

- CI は `php artisan test --coverage --min=90`。下限は実測のすぐ下に置く

## 静的解析とフォーマット

- PHPStan は level 8（`api/phpstan.neon`。null の扱いまで検査する。level 9 以上は mixed の指摘が大半で、費用に見合わないので上げない）。baseline は使わない。対象は `app` と各パッケージの `src`。パッケージを追加したら `paths` にも足す。独自ルール `App\PHPStan\Rules\NoDirectEloquentSaveInServiceRule`（`api/phpstan/Rules/`）が有効
- Pint の設定は `api/pint.json`（preset laravel）。packages にも同じ設定を当てる
- tool は別アプリで、`tool/phpstan.neon`（level 6）と tool の Pint を `make tool-check` で回す
- CI（`.github/workflows/ci.yml`）は5ジョブ: 静的解析・フォーマット / パッケージ単体 / ツール（tool） / テスト（api + packages） / 個人情報の検査（`scripts/check-private-info.sh`。シェルだけで、PHP は使わない）

## ブランチと PR

- main へ直接コミットしない。`feature/` `fix/` `refactor/` `chore/` + 英語ケバブケースのブランチを main から切る。関係の無い修正は別ブランチに分ける
- PR の本文は `.github/pull_request_template.md` の見出しをそのまま使い、各欄を埋める。空欄やコメント（`<!-- -->`）を残さない

| 見出し | 書くこと |
|---|---|
| `## Summary` | 何のための変更か、なぜ必要か。不具合の修正なら原因も |
| `## Changes` | 変更内容の箇条書き。追加・変更したパッケージ、テーブル、エンドポイント、イベント、エラーコード、ドキュメントなど。やっていないこと・後回しにしたことも書く |
| `## Tests` | 実行したコマンドと結果（例: `make check` → 2078 passed）。追加したテスト。落ちたテストがあれば、原因と今回の変更との関係 |
| `## Checklist` | 当てはまる項目にチェックを付ける。当てはまらない項目はチェックせず残す |

- 本文はコミットメッセージの本文を元にしてよいが、テンプレートの見出しに振り分けて書く
- コミット・PR の前に `bash scripts/check-private-info.sh` を通す。個人名・メール・会社名・ホーム配下の絶対パス・トークンをコミットメッセージ・PR 本文・コード・文書に書かない（例示でどうしても要る行だけ、その行に `private-info:allow` と書く）。個人名・会社名の拒否リストは git に入れない `.private-denylist` に書く

## よくある詰まりどころ

- **引数なしの `php artisan migrate` を打った**: 既定接続は sqlite（`.env` の `DB_CONNECTION=sqlite`）で、実DBには何も入らない。`make migrate` を使う
- **マイグレーションを書き換えたのに反映されない**: リリース前は既存のマイグレーションファイルを直接編集する運用で、`make migrate` は適用済みとして飛ばす。`make migrate-fresh` → `make seed` で作り直す（データは消える）。テストDBは指紋の変化で自動的に作り直される
- **`No code coverage driver available`**: イメージが Dockerfile より古い。`make up`（`--build` 付き）で作り直す。コンテナ内で `pecl install` してもイメージには残らない
- **通知が届かない**: `api-queue` が動いているか（`docker compose ps`）、`.env` が `QUEUE_CONNECTION=redis` / `REVERB_HOST=api-reverb` になっているかを見る（`.env.example` 参照）。ジョブの処理状況は `docker compose logs api-queue`。失敗したジョブは system 接続の `failed_jobs` に入る（`QUEUE_FAILED_DRIVER=database-uuids`。`make migrate` で作られる）。一覧は `docker compose exec -T api-php php artisan queue:failed`、再実行は `queue:retry all`。以前の `.env` が `QUEUE_FAILED_DRIVER=file` のままなら `.env.example` に合わせ、常駐の `api-queue` を再起動する（`.env` を変えたら再起動が要る）。`failed_jobs.payload` に個人情報が入りうる点と掃除（`queue:prune-failed --hours=N`、N は運用で決める。現状は手動）は `.claude/database.md` 4節
- **`.env` を書き換えたのに反映されない**: `.env` は単一ファイルの bind マウントで、起動時のファイル実体に固定される。ファイルを置き換える保存方法だとコンテナは古い内容を読み続けるので、`make down` → `make up`。`config:cache` 済みなら `config:clear` も要る
- **ローカルの管理者アカウントが無い**: 以前の `tool/phpunit.xml` は開発用の `nexus-local-admin` に `migrate:fresh` を流していた。今は tool のテストは専用の `nexus-testing-*` を使うので消えないが、それ以前に消えた環境では `AdminAccountSeeder` を流し直す（初回セットアップの最後の行）
- **`./command/setup.sh` は未検証**: コンテナ名・DB 名は現行構成（db-core・db-shard*）に合わせたが、全ボリュームを消す破壊的なスクリプトのため通しでは確かめていない。確実なのは「初回セットアップ」の手順。旧 `api/tests/setup-test-db.sh` は参照元が無く旧構成のままだったので削除した
